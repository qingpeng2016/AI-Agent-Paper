<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DomainException;
use PDOException;
use think\Request;

final class Gateway
{
    public function __construct(private Team $team) {}

    public function authenticate(Request $request, string $path, string $content, bool $reports = false): array
    {
        $get = static fn (string $name): string => (string) $request->header('x-finconnectx-' . $name, '');
        $keyId = $get('key-id');
        $merchant = $get('merchant-no');
        $timestamp = $get('timestamp');
        $nonce = $get('nonce');
        $idempotency = (string) $request->header('idempotency-key','');
        $method = strtoupper($request->method());
        Team::check(preg_match('/^[a-f0-9]{32}$/D',$keyId) === 1 && preg_match('/^[a-zA-Z0-9_-]{1,48}$/D',$merchant) === 1, 'INVALID_CREDENTIAL');
        Team::check(preg_match('/^[0-9]{10}$/D',$timestamp) === 1 && abs(time() - (int) $timestamp) <= 300, 'INVALID_TIMESTAMP');
        Team::check(preg_match('/^[a-fA-F0-9]{24,64}$/D',$nonce) === 1 && preg_match('/^[a-zA-Z0-9_.:-]{0,80}$/D',$idempotency) === 1, 'INVALID_REQUEST');
        Team::check($request->server('QUERY_STRING', '') === '' && ($method === 'GET' ? $content === '' : $idempotency !== ''), 'INVALID_REQUEST');
        $key = $this->team->one("SELECT k.encrypted_aes,k.rsa_public,c.id,c.shop_id,c.payout,s.payin_ip,s.payout_ip,s.currencies FROM fizzpay_key_version k JOIN fizzpay_credential c ON c.id=k.credential_id JOIN team_shop m ON m.id=c.shop_id LEFT JOIN fizzpay_shop_settings s ON s.shop_id=c.shop_id WHERE k.key_id=? AND k.state='ACTIVE' AND c.state='ACTIVE' AND c.payin=1 AND m.code=? AND COALESCE(s.credentials_enabled,1)=1", [$keyId,$merchant]);
        Team::check(!empty($key['rsa_public']) && self::matchesAddress((string) $request->server('REMOTE_ADDR',''), $key['payin_ip'] ?? ''), 'INVALID_CREDENTIAL');
        Team::check(!$reports || ($key['payout'] && self::matchesAddress((string) $request->server('REMOTE_ADDR',''), $key['payout_ip'] ?? '')), 'INSUFFICIENT_SCOPE');
        $canonical = implode("\n",[$method,$path,$merchant,$keyId,$timestamp,$nonce,$idempotency,hash('sha256',$content)]);
        $signature = base64_decode($get('signature'),true);
        Team::check($signature && openssl_verify($canonical,$signature,$key['rsa_public'],OPENSSL_ALGO_SHA256) === 1, 'INVALID_SIGNATURE');
        try {
            $this->team->rows('INSERT INTO fizzpay_api_nonce(key_id,nonce) VALUES(?,?)', [$keyId,strtolower($nonce)]);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) throw new DomainException('NONCE_REPLAY');
            throw $exception;
        }
        $body = [];
        if ($method !== 'GET') {
            $envelope = base64_decode($content,true);
            $aes = base64_decode(Identity::decrypt($key['encrypted_aes']),true);
            Team::check($envelope && strlen($envelope) > 28 && $aes && strlen($aes) === 32, 'INVALID_ENVELOPE');
            $clear = openssl_decrypt(substr($envelope,12,-16),'aes-256-gcm',$aes,OPENSSL_RAW_DATA,substr($envelope,0,12),substr($envelope,-16));
            $body = is_string($clear) ? json_decode($clear,true,32) : null;
            Team::check(is_array($body) && !array_is_list($body), 'INVALID_ENVELOPE');
        }
        return ['key'=>$key,'actor'=>['api_credential'=>(int) $key['id'],'key_id'=>$keyId],'idempotency'=>$idempotency,'body'=>$body];
    }

    public function once(array $auth, string $operation, callable $perform): array
    {
        return $this->team->tx(function () use ($auth,$operation,$perform): array {
            $identity = [$auth['actor']['api_credential'],$operation,$auth['idempotency']];
            $digest = hash('sha256',json_encode(self::ordered($auth['body']),JSON_THROW_ON_ERROR));
            $this->team->rows('INSERT INTO fizzpay_api_request(credential_id,operation,request_key,digest) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE digest=digest', [...$identity,$digest]);
            $row = $this->team->one('SELECT digest,result FROM fizzpay_api_request WHERE credential_id=? AND operation=? AND request_key=? FOR UPDATE',$identity);
            Team::check(hash_equals($row['digest'],$digest), 'IDEMPOTENCY_CONFLICT');
            if ($row['result'] !== null) return json_decode($row['result'],true,32,JSON_THROW_ON_ERROR);
            $result = $perform();
            $this->team->rows('UPDATE fizzpay_api_request SET result=? WHERE credential_id=? AND operation=? AND request_key=?', [json_encode($result,JSON_THROW_ON_ERROR),...$identity]);
            return $result;
        });
    }

    private static function ordered(array $value): array
    {
        if (!array_is_list($value)) ksort($value);
        return array_map(static fn (mixed $child): mixed => is_array($child) ? self::ordered($child) : $child, $value);
    }

    private static function matchesAddress(string $ip, string $allowed): bool
    {
        if ($allowed === '') return true;
        $candidate = @inet_pton($ip);
        if ($candidate === false) return false;
        foreach (explode(',',$allowed) as $entry) {
            [$network,$prefix] = array_pad(explode('/',$entry,2),2,null);
            $binary = @inet_pton($network);
            if ($binary === false || strlen($binary) !== strlen($candidate)) continue;
            $bits = $prefix === null ? strlen($binary)*8 : (int) $prefix;
            $bytes = intdiv($bits,8);
            $remaining = $bits % 8;
            if (substr($candidate,0,$bytes) !== substr($binary,0,$bytes)) continue;
            if ($remaining === 0 || ((ord($candidate[$bytes]) ^ ord($binary[$bytes])) >> (8-$remaining)) === 0) return true;
        }
        return false;
    }
}
