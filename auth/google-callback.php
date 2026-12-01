<?php
require_once(__DIR__ . '/../config/config.php');

// Verify state
if (empty($_GET['state']) || empty($_SESSION['oauth_state']) ||
    !hash_equals($_SESSION['oauth_state'], $_GET['state'])) {
    die('Invalid OAuth state.');
}
unset($_SESSION['oauth_state']);

if (empty($_GET['code'])) {
    header('Location: ' . BASE_URL . '/index.php?error=oauth');
    exit;
}

try {
    $client = new Google\Client();
    $client->setClientId(GOOGLE_CLIENT_ID);
    $client->setClientSecret(GOOGLE_CLIENT_SECRET);
    $client->setRedirectUri(GOOGLE_REDIRECT_URI);

    $client->fetchAccessTokenWithAuthCode($_GET['code']);
    $payload = $client->verifyIdToken();

    if (!$payload || empty($payload['email_verified'])) {
        throw new Exception('Unverified Google account');
    }

    $googleId = $payload['sub'];
    $email    = $payload['email'];
    $name     = $payload['name'] ?? 'google_user';
    $avatar   = $payload['picture'] ?? null;

    // 1. Existing Google user
    $stmt = $pdo->prepare('SELECT * FROM users WHERE user_google_id = ? LIMIT 1');
    $stmt->execute([$googleId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // 2. Link local account by email
    if (!$user) {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE user_email = ? LIMIT 1');
        $stmt->execute([$email]);
        if ($user = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->prepare('UPDATE users SET user_google_id = ?, user_auth_provider = ?, user_avatar_url = ? WHERE user_id = ?')
                ->execute([$googleId, 'google', $avatar, $user['user_id']]);
        }
    }

    // 3. Create new user
    if (!$user) {
        $base = preg_replace('/[^a-z0-9_]/', '', strtolower($name)) ?: 'guser';
        $base = substr($base, 0, 14);
        $username = $base;
        for ($i = 1; ; $i++) {
            $chk = $pdo->prepare('SELECT 1 FROM users WHERE user_username = ? LIMIT 1');
            $chk->execute([$username]);
            if (!$chk->fetchColumn()) break;
            $username = $base . $i;
        }
        $pdo->prepare(
            'INSERT INTO users (user_email, user_username, user_password, user_google_id, user_auth_provider, user_avatar_url, user_role)
             VALUES (?, ?, NULL, ?, ?, ?, ?)'
        )->execute([$email, $username, $googleId, 'google', $avatar, 'user']);

        $stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ?');
        $stmt->execute([$pdo->lastInsertId()]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$user) throw new Exception('Failed to create user');

    // Session
    $_SESSION['user_id']       = (int)$user['user_id'];
    $_SESSION['user_email']    = $user['user_email'];
    $_SESSION['user_username'] = $user['user_username'];
    $_SESSION['user_role']     = $user['user_role'];
    session_regenerate_id(true);

    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'], 'login', 'success_google');

    header('Location: ' . BASE_URL . '/app/' . $_SESSION['user_role'] . '/index.php');
    exit;

} catch (Throwable $e) {
    // TEMPORARY FOR DEBUGGING: Show error on screen instead of redirecting to avoid infinite loops.
    echo "<h1>OAuth Error</h1>";
    echo "<p>" . htmlspecialchars($e->getMessage()) . "</p>";
    echo "<pre>" . htmlspecialchars($e->getTraceAsString()) . "</pre>";
    exit;
}