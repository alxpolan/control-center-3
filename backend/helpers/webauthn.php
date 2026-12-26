<?php

if (!defined('PASSKEY_RP_ID')) {
    define('PASSKEY_RP_ID', 'fringelo.com');
}
if (!defined('PASSKEY_ORIGINS')) {
    define('PASSKEY_ORIGINS', ['https://app.fringelo.com']);
}

class WebAuthnException extends Exception
{
}

class WebAuthn
{
    private const FLAG_USER_PRESENT = 0x01;
    private const FLAG_USER_VERIFIED = 0x04;
    private const FLAG_CREDENTIAL_DATA = 0x40;

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode($value): string
    {
        if (!is_string($value) || $value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            throw new WebAuthnException('Malformed passkey data');
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);
        if ($bytes === false) {
            throw new WebAuthnException('Malformed passkey data');
        }
        return $bytes;
    }

    public static function readChallenge(string $clientDataJson, string $type): string
    {
        $data = json_decode($clientDataJson, true);
        if (!is_array($data) || ($data['type'] ?? null) !== $type) {
            throw new WebAuthnException('Unexpected passkey response');
        }
        if (!in_array($data['origin'] ?? null, PASSKEY_ORIGINS, true) || ($data['crossOrigin'] ?? false) !== false) {
            throw new WebAuthnException('This passkey response comes from another website');
        }
        return self::decode($data['challenge'] ?? null);
    }

    public static function readAuthenticatorData(string $bytes): array
    {
        if (strlen($bytes) < 37 || !hash_equals(hash('sha256', PASSKEY_RP_ID, true), substr($bytes, 0, 32))) {
            throw new WebAuthnException('This passkey belongs to another website');
        }

        $flags = ord($bytes[32]);
        $required = self::FLAG_USER_PRESENT | self::FLAG_USER_VERIFIED;
        if (($flags & $required) !== $required) {
            throw new WebAuthnException('The passkey did not verify you with biometrics or a PIN');
        }

        return ['flags' => $flags, 'sign_count' => unpack('N', substr($bytes, 33, 4))[1]];
    }

    public static function readCredentialId(string $bytes): string
    {
        $flags = self::readAuthenticatorData($bytes)['flags'];
        if (!($flags & self::FLAG_CREDENTIAL_DATA) || strlen($bytes) < 55) {
            throw new WebAuthnException('The passkey response contains no key');
        }
        $length = unpack('n', substr($bytes, 53, 2))[1];
        $credentialId = substr($bytes, 55, $length);
        if ($length < 1 || $length > 1023 || strlen($credentialId) !== $length) {
            throw new WebAuthnException('Malformed passkey data');
        }
        return $credentialId;
    }

    public static function toPem(string $der): string
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        $details = $key ? openssl_pkey_get_details($key) : false;
        $supported = $details && (
            ($details['type'] === OPENSSL_KEYTYPE_EC && ($details['ec']['curve_name'] ?? '') === 'prime256v1')
            || ($details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048)
        );
        if (!$supported) {
            throw new WebAuthnException('This type of passkey is not supported');
        }
        return $details['key'];
    }

    public static function verifySignature(string $pem, string $authenticatorData, string $clientDataJson, string $signature): bool
    {
        $signed = $authenticatorData . hash('sha256', $clientDataJson, true);
        return openssl_verify($signed, $signature, $pem, OPENSSL_ALGO_SHA256) === 1;
    }
}
