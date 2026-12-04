<?php
declare(strict_types=1);

// Experimental format; used only by the blocked, non-public order service layer.
function winverli_order_encrypt_master(
    string $publicKeyPem,
    string $requestId,
    string $userId,
    string $workerId,
    string $keyVersion,
    #[\SensitiveParameter] string $password
): string {
    if (!preg_match('/\A[a-f0-9]{64}\z/', $requestId)
        || !preg_match('/\A[1-9][0-9]{0,18}\z/', $userId)
        || (strlen($userId) === 19 && strcmp($userId, '9223372036854775807') > 0)
        || !preg_match('/\A[a-f0-9]{32}\z/', $workerId)
        || !preg_match('/\A[1-9][0-9]{0,9}\z/', $keyVersion)
        || (strlen($keyVersion) === 10 && strcmp($keyVersion, '2147483647') > 0)
        || strlen($password) < 1 || strlen($password) > 256
        || preg_match('//u', $password) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $password)) {
        throw new InvalidArgumentException('Nieprawidłowe dane szyfrowania zamówienia.');
    }

    $publicKey = openssl_pkey_get_public($publicKeyPem);
    $details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
    if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
        || (int) $details['bits'] < 2048 || (int) $details['bits'] > 4096
        || (int) $details['bits'] % 8 !== 0) {
        throw new InvalidArgumentException('Nieprawidłowy klucz publiczny.');
    }

    $plain = 'WVO1';
    foreach ([$requestId, $userId, $workerId, $keyVersion, $password] as $field) {
        $plain .= pack('N', strlen($field)) . $field;
    }
    $key = random_bytes(64);
    $iv = random_bytes(16);
    $ciphertext = openssl_encrypt($plain, 'aes-256-cbc', substr($key, 0, 32),
        OPENSSL_RAW_DATA, $iv);
    $wrapped = '';
    if (!is_string($ciphertext)
        || !openssl_public_encrypt($key, $wrapped, $publicKey, OPENSSL_PKCS1_OAEP_PADDING)) {
        throw new RuntimeException('Nie udało się zaszyfrować zamówienia.');
    }
    $mac = hash_hmac('sha256', "winverli-order-master-v1\0" . $wrapped . $iv . $ciphertext,
        substr($key, 32, 32), true);
    $encoded = json_encode([
        'version' => 1,
        'wrapped_key' => base64_encode($wrapped),
        'iv' => base64_encode($iv),
        'ciphertext' => base64_encode($ciphertext),
        'mac' => base64_encode($mac),
    ], JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Nie udało się utworzyć koperty.');
    }
    return $encoded;
}
