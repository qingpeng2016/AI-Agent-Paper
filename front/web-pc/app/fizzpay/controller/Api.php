<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\CheckoutFlow;
use app\fizzpay\service\Database;
use app\fizzpay\service\Gateway;
use app\fizzpay\service\Money;
use app\fizzpay\service\Statements;
use app\fizzpay\service\Team;
use DomainException;
use think\admin\Controller;

class Api extends Controller
{
    public function dispatch()
    {
        $method = $this->request->method();
        $path = $this->request->baseUrl();
        if (!preg_match('~^/fizzpay/v1/(platform-keys|payment_orders|payment_intents(?:/(?:FPIN-PI-|PI-)[A-F0-9]{18}(?:/(?:cancel|sandbox/complete|payer|refunds))?)?|refunds/(?:FPIN-RF-|RF-)[A-F0-9]{18}|checkout/sessions|statements(?:/[A-Z]{3}|/version/[1-9][0-9]{0,17}(?:/csv)?)?)$~D',$path,$match)) {
            return json(['error'=>'NOT_FOUND'],404);
        }
        $resource = $match[1];
        $content = $this->request->getContent();
        if (strlen($content) > 65536) return json(['error'=>'PAYLOAD_TOO_LARGE'],413);
        $private = self::platformKey();
        if (!$private) return json(['error'=>'SIGNING_KEY_UNAVAILABLE'],503);
        $details = openssl_pkey_get_details($private);
        $keyId = hash('sha256',$details['key']);
        if ($method === 'GET' && $resource === 'platform-keys') {
            return json(['keys'=>[['keyId'=>$keyId,'algorithm'=>'RS256','publicKey'=>$details['key']]]]);
        }
        $team = new Team(Database::connect());
        $gateway = new Gateway($team);
        $reports = str_starts_with($resource,'statements');
        try {
            $auth = $gateway->authenticate($this->request,$path,$content,$reports);
        } catch (DomainException $exception) {
            return $this->signed(['error'=>$exception->getMessage()],401,$private,$keyId);
        }
        $shop = (int) $auth['key']['shop_id'];
        $checkout = new CheckoutFlow($team);
        $actor = $auth['actor'];
        $data = $auth['body'];
        try {
            if ($reports) {
                [$result,$status,$type] = $this->report($team,$gateway,$auth,$resource,$method,$shop);
                return is_string($result) ? $this->signResponse($result,$status,$private,$keyId,$type) : $this->signed($result,$status,$private,$keyId);
            }
            if ($method === 'POST' && $resource === 'payment_orders') {
                $result = $gateway->once($auth,$resource,function () use ($data,$auth,$checkout,$shop,$actor,$team): array {
                    $currency = Money::currency($data['amount']['currency'] ?? null);
                    $value = Money::fromApiValue($data['amount']['value'] ?? null, $currency);
                    $currencies = json_decode($auth['key']['currencies'] ?? '[]',true);
                    $reference = $data['merchantReference'] ?? null;
                    Team::check(is_string($reference) && trim($reference) !== '', 'INVALID_AMOUNT_OR_REFERENCE');
                    Team::check(!$currencies || in_array($currency,$currencies,true), 'CURRENCY_DISABLED');
                    Team::check(is_string($data['successUrl'] ?? null) && is_string($data['cancelUrl'] ?? null), 'INVALID_CHECKOUT_SESSION');
                    Team::check(($data['paymentMethodTypes'] ?? ['mock']) === ['mock'] && !($data['confirm'] ?? false), 'USE_MOCK_CHECKOUT_SESSION');
                    $trade = $checkout->createIntent($shop,$actor,trim($reference),$currency,$value);
                    $order = self::order($team,$actor['api_credential'],$trade);
                    $token = $checkout->openSession($shop,$actor,[
                        'trade'=>$trade,
                        'credential'=>$actor['api_credential'],
                        'success_url'=>$data['successUrl'],
                        'cancel_url'=>$data['cancelUrl'],
                        'locale'=>$data['locale'] ?? 'zh-CN',
                    ]);
                    $session = $checkout->get($token);
                    return $order + [
                        'sessionId'=>$token,
                        'checkoutUrl'=>'/fizzpay/checkout/index.html?token='.$token,
                        'expiresAt'=>$session['expires_at'].'Z',
                    ];
                });
                return $this->signed($result,200,$private,$keyId);
            }
            if ($method === 'POST' && $resource === 'payment_intents') {
                $result = $gateway->once($auth,$resource,function () use ($data,$auth,$checkout,$shop,$actor,$team): array {
                    $currency = Money::currency($data['amount']['currency'] ?? null);
                    $value = Money::fromApiValue($data['amount']['value'] ?? null, $currency);
                    $currencies = json_decode($auth['key']['currencies'] ?? '[]',true);
                    $reference = $data['merchantReference'] ?? null;
                    Team::check(is_string($reference) && trim($reference) !== '', 'INVALID_AMOUNT_OR_REFERENCE');
                    Team::check(!$currencies || in_array($currency,$currencies,true), 'CURRENCY_DISABLED');
                    Team::check(($data['paymentMethodTypes'] ?? ['mock']) === ['mock'] && !($data['confirm'] ?? false), 'USE_MOCK_CHECKOUT_SESSION');
                    $trade = $checkout->createIntent($shop,$actor,trim($reference),$currency,$value);
                    return self::order($team,$actor['api_credential'],$trade);
                });
                return $this->signed($result,200,$private,$keyId);
            }
            if (str_ends_with($resource,'/refunds')) {
                $trade = explode('/',$resource)[1];
                if (!self::order($team,$actor['api_credential'],$trade)) return $this->signed(['error'=>'NOT_FOUND'],404,$private,$keyId);
                if ($method === 'GET') {
                    return $this->signed(['data'=>$checkout->refunds($shop,$actor,$trade)],200,$private,$keyId);
                }
                if ($method === 'POST') {
                    $reason = $data['reason'] ?? null;
                    Team::check(is_string($reason), 'INVALID_REFUND');
                    $orderRow = $team->one("SELECT currency FROM fizzpay_order WHERE shop_id=? AND credential_id=? AND trade_no=? AND direction='payin'", [$shop, $actor['api_credential'], $trade]);
                    $refundMinor = isset($data['amount']) ? Money::fromApiValue($data['amount'], $orderRow['currency'] ?? 'USD') : null;
                    $result = $gateway->once($auth,$resource,fn (): array => $checkout->refund($shop,$actor,$trade,$refundMinor,trim($reason)));
                    return $this->signed($result,200,$private,$keyId);
                }
            }
            if ($method === 'GET' && str_starts_with($resource,'payment_intents/')) {
                $result = self::order($team,$actor['api_credential'],substr($resource,16));
                return $this->signed($result ?: ['error'=>'NOT_FOUND'],$result ? 200 : 404,$private,$keyId);
            }
            if ($method === 'POST' && $resource === 'checkout/sessions') {
                $result = $gateway->once($auth,$resource,function () use ($data,$checkout,$shop,$actor): array {
                    Team::check(is_string($data['paymentIntent'] ?? null) && (!isset($data['locale']) || is_string($data['locale'])), 'INVALID_CHECKOUT_SESSION');
                    $token = $checkout->openSession($shop,$actor,[
                        'trade'=>$data['paymentIntent'] ?? '',
                        'credential'=>$actor['api_credential'],
                        'success_url'=>$data['successUrl'] ?? '',
                        'cancel_url'=>$data['cancelUrl'] ?? '',
                        'locale'=>$data['locale'] ?? 'zh-CN',
                    ]);
                    $session = $checkout->get($token);
                    return ['id'=>$token,'checkoutUrl'=>'/fizzpay/checkout/index.html?token='.$token,'expiresAt'=>$session['expires_at'].'Z'];
                });
                return $this->signed($result,200,$private,$keyId);
            }
            return $this->signed(['error'=>'METHOD_NOT_ALLOWED'],405,$private,$keyId);
        } catch (DomainException $exception) {
            $status = $exception->getMessage() === 'IDEMPOTENCY_CONFLICT' ? 409 : 400;
            return $this->signed(['error'=>$exception->getMessage()],$status,$private,$keyId);
        }
    }

    private function report(Team $team, Gateway $gateway, array $auth, string $resource, string $method, int $shop): array
    {
        $statements = new Statements($team);
        $data = $auth['body'];
        if ($method === 'POST' && $resource === 'statements') {
            $result = $gateway->once($auth,$resource,function () use ($data,$statements,$shop): array {
                foreach (['cycle','start','end'] as $field) {
                    Team::check(is_string($data[$field] ?? null), 'INVALID_STATEMENT_PERIOD');
                }
                $currency = Money::currency($data['currency'] ?? null);
                $id = $statements->generate($shop,$currency,$data['cycle'],$data['start'],$data['end'],($data['newVersion'] ?? false) === true);
                $row = $statements->open($shop,$id);
                unset($row['snapshot'],$row['shop_id']);
                if (isset($row['data'], $row['currency'])) {
                    $row['data'] = Statements::formatDataForApi($row['data'], $row['currency']);
                }
                return $row;
            });
            return [$result,200,null];
        }
        if ($method === 'GET' && preg_match('~^statements/version/([0-9]+)(/csv)?$~D',$resource,$path)) {
            $statement = $statements->open($shop,(int) $path[1]);
            if (!$statement) return [['error'=>'NOT_FOUND'],404,null];
            if (!empty($path[2])) return [$statements->csv($statement),200,'text/csv; charset=UTF-8'];
            unset($statement['snapshot'],$statement['shop_id']);
            return [$statement,200,null];
        }
        if ($method === 'GET' && strlen($resource) === 14 && str_starts_with($resource,'statements/')) {
            return [['data'=>$statements->versions($shop,Money::currency(substr($resource,11)))],200,null];
        }
        return [['error'=>'METHOD_NOT_ALLOWED'],405,null];
    }

    private static function order(Team $team, int $credential, string $trade): array
    {
        $row = $team->one("SELECT trade_no,merchant_reference,currency,amount,state,captured,refunded,fee FROM fizzpay_order WHERE credential_id=? AND trade_no=? AND direction='payin'", [$credential,$trade]);
        if (!$row) {
            return [];
        }
        return [
            'id' => $row['trade_no'],
            'merchantReference' => $row['merchant_reference'],
            'amount' => Money::apiAmountPair((int) $row['amount'], $row['currency']),
            'status' => strtolower($row['state']),
            'captured' => Money::toApiValue((int) $row['captured'], $row['currency']),
            'refunded' => Money::toApiValue((int) ($row['refunded'] ?? 0), $row['currency']),
            'fee' => Money::toApiValue((int) $row['fee'], $row['currency']),
        ];
    }

    private static function platformKey(): \OpenSSLAsymmetricKey|false
    {
        $file = getenv('FIZZPAY_API_SIGNING_KEY') ?: dirname(__DIR__,3) . '/runtime/fizzpay/platform-signing.pem';
        if (!$file || !is_readable($file)) return false;
        $private = openssl_pkey_get_private((string) file_get_contents($file));
        $details = $private ? openssl_pkey_get_details($private) : false;
        return $details && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048 ? $private : false;
    }

    private function signed(array $data,int $status,\OpenSSLAsymmetricKey $key,string $keyId)
    {
        $body = json_encode($data,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $this->signResponse($body,$status,$key,$keyId,'application/json; charset=UTF-8');
    }

    private function signResponse(string $body,int $status,\OpenSSLAsymmetricKey $key,string $keyId,string $type)
    {
        if (!openssl_sign($body,$signature,$key,OPENSSL_ALGO_SHA256)) abort(500);
        return response($body,$status)->header(['Content-Type'=>$type,'Cache-Control'=>'no-store','X-Finconnectx-Platform-Key-Id'=>$keyId,'X-Finconnectx-Signature'=>base64_encode($signature)]);
    }
}
