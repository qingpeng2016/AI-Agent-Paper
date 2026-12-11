<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\CheckoutFlow;
use app\fizzpay\service\Database;
use app\fizzpay\service\PayCashier;
use app\fizzpay\service\PaymentConfiguration;
use app\fizzpay\service\SandboxEnvironment;
use app\fizzpay\service\Team;
use DomainException;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelMedium;
use Endroid\QrCode\RoundBlockSizeMode\RoundBlockSizeModeMargin;
use Endroid\QrCode\Writer\PngWriter;
use think\admin\Controller;

/** FizzPay 付款人收银台（收款信息 / 托管模拟支付）。 */
class Pay extends Controller
{
    public function index()
    {
        $token = $this->request->get('token', '');
        if (!is_string($token) || preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            abort(404, '未找到支付链接');
        }
        $team = new Team(Database::connect());
        $checkout = new CheckoutFlow($team);
        $session = $checkout->get($token);
        if (!$session) {
            abort(404, '未找到支付链接');
        }
        $sandboxEnv = new SandboxEnvironment($team);
        $isSandbox = $sandboxEnv->isRequestSandbox($this->request);
        $orderId = (int) $session['order_id'];
        $detail = $team->one('SELECT extra FROM fizzpay_order_detail WHERE order_id=?', [$orderId]);
        $extra = is_string($detail['extra'] ?? null) ? json_decode($detail['extra'], true) : [];
        if (!is_array($extra)) {
            $extra = [];
        }
        $payFlow = (string) ($extra['flow'] ?? PaymentConfiguration::FLOW_PAYMENT_INFO);
        $payUrl = '/fizzpay/pay/index.html?token=' . $token;
        $error = '';
        if ($this->request->isPost()) {
            $action = (string) $this->request->post('action', '');
            try {
                if ($action === 'sandbox_simulate') {
                    Team::check($isSandbox, '模拟付款仅沙盒环境可用');
                    $checkout->sandboxSimulatePayin($token, (string) $this->request->post('csrf', ''));

                    return redirect($payUrl, 303);
                }
                if ($payFlow === PaymentConfiguration::FLOW_HOSTED_CHECKOUT) {
                    $checkout->advance(
                        $token,
                        (string) $this->request->post('csrf', ''),
                        $action,
                        $this->request->post('challenge') === '1',
                    );

                    return redirect($payUrl, 303);
                }
            } catch (DomainException $exception) {
                $error = $exception->getMessage();
            }
        }
        $chain = '';
        if ($payFlow === PaymentConfiguration::FLOW_PAYMENT_INFO) {
            $existing = is_array($extra['paymentInfo'] ?? null) ? $extra['paymentInfo'] : [];
            $chain = (string) ($existing['chain'] ?? '');
            $needsMock = $isSandbox || (
                trim((string) ($existing['address'] ?? '')) === ''
                && trim((string) ($existing['accountNumber'] ?? '')) === ''
                && trim((string) ($existing['pixKey'] ?? '')) === ''
                && trim((string) ($existing['clabe'] ?? '')) === ''
            );
            if ($needsMock) {
                $extra['paymentInfo'] = PayCashier::mockPaymentInfo(
                    (string) $session['currency'],
                    (int) $session['amount'],
                    $chain,
                    (string) $session['trade_no'],
                );
                $team->rows(
                    'UPDATE fizzpay_order_detail SET extra=? WHERE order_id=?',
                    [json_encode($extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $orderId],
                );
            }
        }
        if (is_array($extra['paymentInfo'] ?? null)) {
            $extra['paymentInfo'] = PayCashier::normalizePaymentInfo($extra['paymentInfo']);
        }
        $state = $session['state'];
        if (in_array($state, ['OPEN', 'CHALLENGE'], true) && $session['expires_at'] <= gmdate('Y-m-d H:i:s')) {
            $state = 'EXPIRED';
        }
        $orderState = strtoupper((string) ($session['order_state'] ?? ''));
        $paymentInfo = is_array($extra['paymentInfo'] ?? null) ? $extra['paymentInfo'] : [];
        $qrUrl = PayCashier::qrPayload($paymentInfo) !== ''
            ? '/fizzpay/pay/qr.html?token=' . rawurlencode($token)
            : '';
        $brand = json_decode($session['brand_snapshot'] ?? '{}', true);
        if (!is_array($brand)) {
            $brand = [];
        }
        $escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/pay/index.php';
        return response(ob_get_clean())->header([
            'Cache-Control' => 'no-store',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function qr()
    {
        $token = $this->request->get('token', '');
        if (!is_string($token) || preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            abort(404);
        }
        $team = new Team(Database::connect());
        $session = (new CheckoutFlow($team))->get($token);
        if (!$session) {
            abort(404);
        }
        $detail = $team->one('SELECT extra FROM fizzpay_order_detail WHERE order_id=?', [(int) $session['order_id']]);
        $extra = is_string($detail['extra'] ?? null) ? json_decode($detail['extra'], true) : [];
        $paymentInfo = is_array($extra['paymentInfo'] ?? null) ? $extra['paymentInfo'] : [];
        $payload = PayCashier::qrPayload($paymentInfo);
        if ($payload === '') {
            abort(404);
        }
        $result = Builder::create()
            ->writer(new PngWriter())
            ->data($payload)
            ->encoding(new Encoding('UTF-8'))
            ->errorCorrectionLevel(new ErrorCorrectionLevelMedium())
            ->size(280)
            ->margin(12)
            ->roundBlockSizeMode(new RoundBlockSizeModeMargin())
            ->build();

        return response($result->getString())->header([
            'Content-Type' => $result->getMimeType(),
            'Cache-Control' => 'no-store',
        ]);
    }
}