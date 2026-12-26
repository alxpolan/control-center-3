<?php

require_once __DIR__ . '/../helpers/webauthn.php';
require_once __DIR__ . '/AuthController.php';

class PasskeyController
{
    private const CHALLENGE_TTL = 300;
    private const MAX_PASSKEYS = 20;
    private const TRANSPORTS = ['usb', 'nfc', 'ble', 'smart-card', 'hybrid', 'internal'];

    private function run(string $sql, array $params = [])
    {
        return mysqli_execute_query($GLOBALS['con'], $sql, $params);
    }

    private function rows(string $sql, array $params = []): array
    {
        return mysqli_fetch_all($this->run($sql, $params), MYSQLI_ASSOC);
    }

    private function createChallenge(?int $userId): string
    {
        $challenge = random_bytes(32);
        $this->run('DELETE FROM passkey_challenges WHERE expires_at < ?', [time()]);
        $this->run(
            'INSERT INTO passkey_challenges (challenge_hash, user_id, expires_at) VALUES (?, ?, ?)',
            [hash('sha256', $challenge), $userId, time() + self::CHALLENGE_TTL]
        );
        return WebAuthn::encode($challenge);
    }

    private function consumeChallenge(string $challenge, ?int $userId): void
    {
        $this->run(
            'DELETE FROM passkey_challenges WHERE challenge_hash = ? AND user_id <=> ? AND expires_at >= ?',
            [hash('sha256', $challenge), $userId, time()]
        );
        if (mysqli_affected_rows($GLOBALS['con']) !== 1) {
            throw new WebAuthnException('This request has expired. Please try again.');
        }
    }

    private function descriptors(array $passkeys): array
    {
        return array_map(fn($passkey) => [
            'type' => 'public-key',
            'id' => $passkey['credential_id'],
            'transports' => json_decode($passkey['transports'], true)
        ], $passkeys);
    }

    private function publicData(array $passkey): array
    {
        return [
            'id' => (int) $passkey['id'],
            'name' => $passkey['name'],
            'created_at' => (int) $passkey['created_at'],
            'last_used_at' => $passkey['last_used_at'] === null ? null : (int) $passkey['last_used_at']
        ];
    }

    public function list(Request $request, Response $response): void
    {
        $passkeys = $this->rows('SELECT * FROM user_passkeys WHERE user_id = ? ORDER BY created_at DESC, id DESC', [$request->userID]);
        $response->success(['passkeys' => array_map([$this, 'publicData'], $passkeys)]);
    }

    public function registerOptions(Request $request, Response $response): void
    {
        $user = $this->rows('SELECT userID, email, firstname, lastname, password FROM control_center_users WHERE userID = ?', [$request->userID])[0] ?? null;
        $password = $request->input('password', '');
        if (!$user || !is_string($password) || $password === '' || !password_verify(escape_string($password), $user['password'])) {
            $response->error('The password is not correct.', 403);
            return;
        }

        $passkeys = $this->rows('SELECT * FROM user_passkeys WHERE user_id = ?', [$request->userID]);
        if (count($passkeys) >= self::MAX_PASSKEYS) {
            $response->error('You can save up to ' . self::MAX_PASSKEYS . ' passkeys. Remove one first.', 409);
            return;
        }

        $response->success(['options' => [
            'rp' => ['id' => PASSKEY_RP_ID, 'name' => 'Fringelo'],
            'user' => [
                'id' => $passkeys[0]['user_handle'] ?? WebAuthn::encode(random_bytes(32)),
                'name' => $user['email'],
                'displayName' => trim($user['firstname'] . ' ' . $user['lastname']) ?: $user['email']
            ],
            'challenge' => $this->createChallenge($request->userID),
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],
                ['type' => 'public-key', 'alg' => -257]
            ],
            'timeout' => self::CHALLENGE_TTL * 1000,
            'excludeCredentials' => $this->descriptors($passkeys),
            'authenticatorSelection' => [
                'residentKey' => 'required',
                'requireResidentKey' => true,
                'userVerification' => 'required'
            ],
            'attestation' => 'none'
        ]]);
    }

    public function register(Request $request, Response $response): void
    {
        try {
            $clientData = WebAuthn::decode($request->input('clientDataJSON'));
            $this->consumeChallenge(WebAuthn::readChallenge($clientData, 'webauthn.create'), $request->userID);

            $authenticatorData = WebAuthn::decode($request->input('authenticatorData'));
            $signCount = WebAuthn::readAuthenticatorData($authenticatorData)['sign_count'];
            $credentialId = WebAuthn::readCredentialId($authenticatorData);
            $publicKey = WebAuthn::toPem(WebAuthn::decode($request->input('publicKey')));
            $userHandle = WebAuthn::encode(WebAuthn::decode($request->input('userHandle')));
        } catch (WebAuthnException $e) {
            $response->error($e->getMessage(), 400);
            return;
        }

        if (strlen($userHandle) > 64) {
            $response->error('Malformed passkey data', 400);
            return;
        }

        $hash = hash('sha256', $credentialId);
        if ($this->rows('SELECT id FROM user_passkeys WHERE credential_hash = ?', [$hash])) {
            $response->error('This passkey is already saved.', 409);
            return;
        }

        $transports = $request->input('transports', []);
        $transports = is_array($transports) ? array_values(array_intersect(self::TRANSPORTS, $transports)) : [];
        $name = $request->input('name', '');
        $name = is_string($name) ? mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $name) ?? ''), 0, 100) : '';

        $this->run(
            'INSERT INTO user_passkeys (user_id, user_handle, credential_hash, credential_id, public_key, sign_count, transports, name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$request->userID, $userHandle, $hash, WebAuthn::encode($credentialId), $publicKey, $signCount, json_encode($transports), $name !== '' ? $name : 'Passkey', time()]
        );

        $passkey = $this->rows('SELECT * FROM user_passkeys WHERE credential_hash = ?', [$hash])[0];
        $response->success(['passkey' => $this->publicData($passkey)]);
    }

    public function delete(Request $request, Response $response): void
    {
        $this->run('DELETE FROM user_passkeys WHERE id = ? AND user_id = ?', [(int) $request->params['id'], $request->userID]);
        if (mysqli_affected_rows($GLOBALS['con']) !== 1) {
            $response->error('Passkey not found', 404);
            return;
        }
        $response->success([]);
    }

    public function loginOptions(Request $request, Response $response): void
    {
        $response->success(['options' => [
            'rpId' => PASSKEY_RP_ID,
            'challenge' => $this->createChallenge(null),
            'timeout' => self::CHALLENGE_TTL * 1000,
            'userVerification' => 'required'
        ]]);
    }

    public function login(Request $request, Response $response): void
    {
        global $jwt_secret;

        try {
            $clientData = WebAuthn::decode($request->input('clientDataJSON'));
            $this->consumeChallenge(WebAuthn::readChallenge($clientData, 'webauthn.get'), null);

            $credentialId = WebAuthn::decode($request->input('id'));
            $authenticatorData = WebAuthn::decode($request->input('authenticatorData'));
            $signature = WebAuthn::decode($request->input('signature'));
            $userHandle = WebAuthn::encode(WebAuthn::decode($request->input('userHandle')));
            $signCount = WebAuthn::readAuthenticatorData($authenticatorData)['sign_count'];
        } catch (WebAuthnException $e) {
            $response->error($e->getMessage(), 400);
            return;
        }

        $passkey = $this->rows('SELECT * FROM user_passkeys WHERE credential_hash = ?', [hash('sha256', $credentialId)])[0] ?? null;
        $user = $passkey ? ($this->rows('SELECT * FROM control_center_users WHERE userID = ?', [$passkey['user_id']])[0] ?? null) : null;
        if (!$user) {
            $response->error('This passkey is not linked to a Fringelo account. Sign in with your password instead.', 401);
            return;
        }

        $storedCount = (int) $passkey['sign_count'];
        $cloned = ($storedCount > 0 || $signCount > 0) && $signCount <= $storedCount;
        if (
            $cloned
            || !hash_equals($passkey['user_handle'], $userHandle)
            || !WebAuthn::verifySignature($passkey['public_key'], $authenticatorData, $clientData, $signature)
        ) {
            $response->error('The passkey could not be verified.', 401);
            return;
        }

        $this->run('UPDATE user_passkeys SET sign_count = ?, last_used_at = ? WHERE id = ?', [$signCount, time(), $passkey['id']]);
        header('Cache-Control: no-store');
        $response->json((new AuthController())->loginSuccessResponse($user, $jwt_secret));
    }
}
