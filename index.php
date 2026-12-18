<?php
declare(strict_types=1);

session_name('heartlink_session');

session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax'
]);

session_start();

/*
|--------------------------------------------------------------------------
| HEARTLINK APPLICATION
|--------------------------------------------------------------------------
| PHP 8.3, MySQL-compatible TiDB Cloud, PDO and cURL.
| Database credentials must be configured in Render environment variables.
*/

const APP_NAME = 'HeartLink';
const AI_LABEL = 'AI personality';

/*
|--------------------------------------------------------------------------
| DATABASE CONNECTION - TIDB CLOUD
|--------------------------------------------------------------------------
*/

$dbHost = getenv('DB_HOST') ?: 'localhost';
$dbPort = (int)(getenv('DB_PORT') ?: 4000);
$dbName = getenv('DB_NAME') ?: 'heartlink';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';

$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,

        // Verify TiDB Cloud TLS certificate.
        PDO::MYSQL_ATTR_SSL_CA => '/etc/ssl/certs/ca-certificates.crt',
        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
    ]);

} catch (Throwable $e) {
    error_log('HeartLink database connection error: ' . $e->getMessage());

    http_response_code(500);
    exit('Database connection failed. Please check the server configuration.');
}

/*
|--------------------------------------------------------------------------
| HELPER FUNCTIONS
|--------------------------------------------------------------------------
*/

function e(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}

function check_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419);
        exit('Security token expired. Refresh and try again.');
    }
}

function user(): ?array {
    return $_SESSION['user'] ?? null;
}

function require_login(): void {
    if (!user()) {
        header('Location: ?page=login');
        exit;
    }
}

function require_admin(): void {
    require_login();
    if ((user()['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Access denied. Administrator permission is required.');
    }
}

function flash(string $msg): void {
    $_SESSION['flash'] = $msg;
}

function go(string $url = '?'): never {
    header("Location: {$url}");
    exit;
}


/* Paystack checkout helpers and package catalogue. */
function paystack_request(string $method, string $path, ?array $payload = null): array {
    $secret = getenv('PAYSTACK_SECRET_KEY') ?: '';
    if ($secret === '') throw new RuntimeException('Paystack is not configured. Please contact support.');
    $ch = curl_init('https://api.paystack.co' . $path);
    $headers = ['Authorization: Bearer ' . $secret, 'Content-Type: application/json', 'Accept: application/json'];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>strtoupper($method), CURLOPT_HTTPHEADER=>$headers, CURLOPT_TIMEOUT=>30]);
    if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false || $status < 200 || $status >= 300) {
        error_log('HeartLink Paystack API error: HTTP '.$status.' '.$err);
        throw new RuntimeException('Unable to contact Paystack. Please try again.');
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['status'])) throw new RuntimeException('Paystack did not accept the request.');
    return $data;
}

$pdo->exec("CREATE TABLE IF NOT EXISTS payment_transactions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 reference VARCHAR(120) NOT NULL UNIQUE,
 package_code VARCHAR(40) NOT NULL,
 amount_kobo INT UNSIGNED NOT NULL,
 currency CHAR(3) NOT NULL DEFAULT 'NGN',
 status ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 paid_at DATETIME NULL,
 INDEX(user_id,status),
 CONSTRAINT fk_payment_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB");

/* Real-member conversations are stored separately from AI conversations. */
$pdo->exec("CREATE TABLE IF NOT EXISTS real_chats (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_one_id BIGINT UNSIGNED NOT NULL,
 user_two_id BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_real_chat_pair(user_one_id,user_two_id),
 FOREIGN KEY(user_one_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(user_two_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE IF NOT EXISTS real_messages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 chat_id BIGINT UNSIGNED NOT NULL,
 sender_id BIGINT UNSIGNED NOT NULL,
 body TEXT NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(chat_id) REFERENCES real_chats(id) ON DELETE CASCADE,
 FOREIGN KEY(sender_id) REFERENCES users(id) ON DELETE CASCADE,
 INDEX idx_real_messages_chat(chat_id,id),
 INDEX idx_real_messages_sender_date(sender_id,created_at)
) ENGINE=InnoDB");
/* Google OAuth account links. */
$pdo->exec("CREATE TABLE IF NOT EXISTS oauth_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 provider VARCHAR(30) NOT NULL,
 provider_subject VARCHAR(191) NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 email VARCHAR(190) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_oauth_provider_subject(provider,provider_subject),
 UNIQUE KEY uq_oauth_user_provider(user_id,provider),
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB");

/* Audit trail for administrator wallet credits. */
$pdo->exec("CREATE TABLE IF NOT EXISTS admin_coin_adjustments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, admin_user_id BIGINT UNSIGNED NOT NULL, member_user_id BIGINT UNSIGNED NOT NULL, coins_added INT UNSIGNED NOT NULL, reason VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_admin_coin_member(member_user_id,created_at), FOREIGN KEY(admin_user_id) REFERENCES users(id) ON DELETE CASCADE, FOREIGN KEY(member_user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB");


$heartlinkPackages = [
 'coins_500'=>['label'=>'500 Gift Coins','amount'=>200000,'coins'=>500],
 'coins_1500'=>['label'=>'1,500 Gift Coins','amount'=>500000,'coins'=>1500],
 'coins_4000'=>['label'=>'4,000 Gift Coins','amount'=>1200000,'coins'=>4000],
 'premium_daily'=>['label'=>'Premium Daily','amount'=>30000,'coins'=>0,'days'=>1],
 'premium_weekly'=>['label'=>'Premium Weekly','amount'=>100000,'coins'=>0,'days'=>7],
 'premium_monthly'=>['label'=>'Premium Monthly','amount'=>300000,'coins'=>0,'days'=>30],
 'premium_yearly'=>['label'=>'Premium Annual','amount'=>3000000,'coins'=>0,'days'=>365]
];

function active_subscription(PDO $pdo, int $userId): ?array {
    $q=$pdo->prepare("SELECT plan_code,ends_at FROM subscriptions WHERE user_id=? AND status='active' AND starts_at<=UTC_TIMESTAMP() AND ends_at>UTC_TIMESTAMP() ORDER BY ends_at DESC LIMIT 1");
    $q->execute([$userId]);
    $row=$q->fetch();
    return $row ?: null;
}

function chat_daily_limit(?array $subscription): int {
    if (!$subscription) return 10;
    return match ($subscription['plan_code']) {
        'premium_daily' => 30,
        'premium_weekly' => 75,
        'premium_monthly' => 150,
        'premium_yearly' => 1000000,
        default => 10
    };
}

/* AI usage has its own allowance, separate from real-member messaging. */
function ai_daily_limit(?array $subscription): int {
    if (!$subscription) return 10;
    return match ($subscription['plan_code']) {
        'premium_daily' => 30,
        'premium_weekly' => 50,
        'premium_monthly' => 100,
        'premium_yearly' => 150,
        default => 10
    };
}

/*
|--------------------------------------------------------------------------
| AI CONVERSATION
|--------------------------------------------------------------------------
*/

function ai_reply(
    PDO $pdo,
    int $personalityId,
    int $userId,
    string $message
): string {

    $q = $pdo->prepare(
        "SELECT * FROM ai_personalities WHERE id=? AND active=1"
    );

    $q->execute([$personalityId]);
    $ai = $q->fetch();

    if (!$ai) {
        throw new RuntimeException('AI personality not found.');
    }

    $key = getenv('GROQ_API_KEY') ?: '';

    if ($key === '') {
        return 'AI chat is not configured yet. The administrator must add GROQ_API_KEY in the Render environment.';
    }

    $model = getenv('GROQ_MODEL') ?: 'openai/gpt-oss-20b';

    $sys = "You are {$ai['display_name']}, a clearly disclosed AI dating companion on HeartLink. Never claim to be a human or imply you are a real member. Your profile is labelled AI. Be warm, playful, respectful, age-appropriate, and conversational. Do not pressure users for money, intimate images, contact details, or off-platform communication. Do not provide medical, legal, or financial advice. Personality description: {$ai['bio']}. Interests: {$ai['interests']}. Keep replies concise and ask natural follow-up questions.";

    $body = [
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => $message]
        ],
        'max_tokens' => 220,
        'temperature' => 0.8
    ];

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $key
        ],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_TIMEOUT => 35
    ]);

    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $status < 200 || $status >= 300) {
        error_log('HeartLink Groq API error: HTTP ' . $status . ' ' . $curlError . ' ' . (is_string($raw) ? $raw : ''));
        throw new RuntimeException(
            'AI service is temporarily unavailable. Please try again later.'
        );
    }

    $data = json_decode($raw, true);
    $out = trim((string)($data['choices'][0]['message']['content'] ?? ''));

    if ($out === '') {
        error_log('HeartLink Groq returned an empty or invalid response.');
        throw new RuntimeException(
            'The AI service returned an empty response. Please try again.'
        );
    }

    return mb_substr($out, 0, 3000);
}

/*
|--------------------------------------------------------------------------
| PAGE AND NOTIFICATIONS
|--------------------------------------------------------------------------
*/

$page = $_GET['page'] ?? 'home';

$notice = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

/* Google OAuth routes run before HTML output. */
if ($page === 'google_start') {
    $clientId = getenv('GOOGLE_CLIENT_ID') ?: '';
    $redirectUri = getenv('GOOGLE_REDIRECT_URI') ?: 'https://heartlink-l08i.onrender.com/?page=google_callback';
    if ($clientId === '') { flash('Google sign-in is not configured yet.'); go('?page=register'); }
    $state = bin2hex(random_bytes(32));
    $_SESSION['google_oauth_state'] = $state;
    go('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id'=>$clientId,'redirect_uri'=>$redirectUri,'response_type'=>'code',
        'scope'=>'openid email profile','state'=>$state,'prompt'=>'select_account'
    ]));
}
if ($page === 'google_callback') {
    $expected = (string)($_SESSION['google_oauth_state'] ?? '');
    unset($_SESSION['google_oauth_state']);
    if ($expected === '' || !hash_equals($expected, (string)($_GET['state'] ?? ''))) {
        flash('Google sign-in could not be verified. Please try again.'); go('?page=login');
    }
    if (!empty($_GET['error']) || empty($_GET['code'])) { flash('Google sign-in was cancelled.'); go('?page=login'); }
    $clientId = getenv('GOOGLE_CLIENT_ID') ?: '';
    $clientSecret = getenv('GOOGLE_CLIENT_SECRET') ?: '';
    $redirectUri = getenv('GOOGLE_REDIRECT_URI') ?: 'https://heartlink-l08i.onrender.com/?page=google_callback';
    try {
        if ($clientId === '' || $clientSecret === '') throw new RuntimeException('Google sign-in is not configured.');
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS=>http_build_query(['code'=>(string)$_GET['code'],'client_id'=>$clientId,
            'client_secret'=>$clientSecret,'redirect_uri'=>$redirectUri,'grant_type'=>'authorization_code']),
            CURLOPT_TIMEOUT=>20]);
        $raw = curl_exec($ch); $status = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        $token = is_string($raw) ? json_decode($raw,true) : null;
        if ($status !== 200 || empty($token['access_token'])) throw new RuntimeException('Google token exchange failed.');
        $ch = curl_init('https://openidconnect.googleapis.com/v1/userinfo');
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token['access_token']],CURLOPT_TIMEOUT=>20]);
        $raw = curl_exec($ch); $status = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        $g = is_string($raw) ? json_decode($raw,true) : null;
        if ($status !== 200 || !is_array($g) || empty($g['sub']) || empty($g['email']) || empty($g['email_verified'])) throw new RuntimeException('Google did not provide a verified email.');
        $email = strtolower(trim((string)$g['email']));
        $q = $pdo->prepare("SELECT u.id,u.name,u.role,u.status FROM oauth_accounts a JOIN users u ON u.id=a.user_id WHERE a.provider='google' AND a.provider_subject=? LIMIT 1");
        $q->execute([(string)$g['sub']]); $account = $q->fetch();
        if (!$account) {
            $q = $pdo->prepare('SELECT id,name,role,status FROM users WHERE email=? LIMIT 1');
            $q->execute([$email]); $account = $q->fetch();
            if ($account) {
                if ($account['status'] !== 'active') throw new RuntimeException('This account is not active.');
                $pdo->prepare("INSERT INTO oauth_accounts(provider,provider_subject,user_id,email) VALUES('google',?,?,?)")->execute([(string)$g['sub'],(int)$account['id'],$email]);
            } else {
                $_SESSION['pending_google'] = ['sub'=>(string)$g['sub'],'email'=>$email,'name'=>mb_substr(trim((string)($g['name'] ?? '')),0,80)];
                go('?page=google_complete');
            }
        }
        if ($account['status'] !== 'active') throw new RuntimeException('This account is not active.');
        session_regenerate_id(true);
        $adminEmail = strtolower(trim((string)(getenv('ADMIN_EMAIL') ?: '')));
        $role = ($adminEmail !== '' && hash_equals($adminEmail,$email)) ? 'admin' : $account['role'];
        $_SESSION['user'] = ['id'=>(int)$account['id'],'name'=>$account['name'],'role'=>$role];
        flash('You are signed in with Google.'); go('?page=discover');
    } catch (Throwable $ex) {
        error_log('HeartLink Google OAuth: '.$ex->getMessage());
        flash($ex->getMessage()); go('?page=login');
    }
}

/* Paystack return: verify the transaction directly with Paystack before fulfilment. */
if ($page === 'payment_return') {
    if (!user()) { flash('Please log in to verify your payment.'); go('?page=login'); }
    $reference = trim((string)($_GET['reference'] ?? $_GET['trxref'] ?? ''));
    if ($reference === '' || strlen($reference) > 120) { flash('Invalid payment reference.'); go('?page=wallet'); }
    try {
        $q = $pdo->prepare('SELECT * FROM payment_transactions WHERE reference=? AND user_id=? LIMIT 1');
        $q->execute([$reference, user()['id']]);
        $tx = $q->fetch();
        if (!$tx) throw new RuntimeException('HeartLink payment record not found.');
        if ($tx['status'] === 'paid') { flash('This payment has already been confirmed.'); go('?page=wallet'); }
        if ($tx['status'] !== 'pending') throw new RuntimeException('This payment is not awaiting confirmation.');

        $verified = paystack_request('GET', '/transaction/verify/' . rawurlencode($reference));
        $payment = $verified['data'] ?? [];
        $pkg = $heartlinkPackages[$tx['package_code']] ?? null;
        $eq = $pdo->prepare('SELECT email FROM users WHERE id=?');
        $eq->execute([user()['id']]);
        $accountEmail = (string)$eq->fetchColumn();
        if (!$pkg ||
            ($payment['status'] ?? '') !== 'success' ||
            (int)($payment['amount'] ?? 0) !== (int)$tx['amount_kobo'] ||
            (int)$tx['amount_kobo'] !== (int)$pkg['amount'] ||
            strtoupper((string)($payment['currency'] ?? '')) !== 'NGN' ||
            (string)($payment['reference'] ?? '') !== $reference ||
            strtolower((string)($payment['customer']['email'] ?? '')) !== strtolower($accountEmail)) {
            throw new RuntimeException('Payment verification failed. No coins or subscription have been issued.');
        }

        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT * FROM payment_transactions WHERE reference=? AND user_id=? FOR UPDATE');
        $lock->execute([$reference, user()['id']]);
        $locked = $lock->fetch();
        if (!$locked) throw new RuntimeException('Payment record not found.');
        if ($locked['status'] === 'paid') {
            $pdo->commit();
            flash('This payment has already been confirmed.');
            go('?page=wallet');
        }
        if ($locked['status'] !== 'pending') throw new RuntimeException('Payment was already processed.');

        if ((int)$pkg['coins'] > 0) {
            $credit = $pdo->prepare('UPDATE wallets SET coins=coins+? WHERE user_id=?');
            $credit->execute([(int)$pkg['coins'], user()['id']]);
            if ($credit->rowCount() !== 1) throw new RuntimeException('Wallet credit failed. Contact support with reference ' . $reference);
        } else {
            $days = (int)($pkg['days'] ?? 0);
            if ($days < 1) throw new RuntimeException('Invalid subscription duration.');
            $active = $pdo->prepare("SELECT MAX(ends_at) FROM subscriptions WHERE user_id=? AND status='active' AND ends_at>UTC_TIMESTAMP()");
            $active->execute([user()['id']]);
            $existingEnd = $active->fetchColumn();
            $start = $existingEnd ? (string)$existingEnd : gmdate('Y-m-d H:i:s');
            $end = gmdate('Y-m-d H:i:s', strtotime($start . ' +' . $days . ' days'));
            $pdo->prepare("UPDATE subscriptions SET status='expired' WHERE user_id=? AND status='active' AND ends_at<=UTC_TIMESTAMP()")->execute([user()['id']]);
            $pdo->prepare("INSERT INTO subscriptions(user_id,plan_code,status,provider_reference,starts_at,ends_at) VALUES(?,?,'active',?,?,?)")
                ->execute([user()['id'], $tx['package_code'], $reference, $start, $end]);
        }
        $pdo->prepare("UPDATE payment_transactions SET status='paid',paid_at=UTC_TIMESTAMP() WHERE id=?")->execute([$locked['id']]);
        $pdo->commit();
        flash((int)$pkg['coins'] > 0 ? number_format((int)$pkg['coins']).' gift coins added to your wallet.' : 'HeartLink Premium is now active.');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('HeartLink Paystack verification: '.$ex->getMessage());
        flash($ex->getMessage());
    }
    go('?page=wallet');
}

/*
|--------------------------------------------------------------------------
| FORM ACTIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    check_csrf();

    $action = $_POST['action'] ?? '';

    try {

        if ($action === 'google_complete') {
            $pending = $_SESSION['pending_google'] ?? null;
            if (!is_array($pending) || empty($pending['sub']) || empty($pending['email'])) throw new RuntimeException('Your Google sign-in session expired. Please start again.');
            $dob = (string)($_POST['date_of_birth'] ?? '');
            $gender = (string)($_POST['gender'] ?? '');
            if (!$dob || !in_array($gender,['Woman','Man','Non-binary','Prefer not to say'],true)) throw new RuntimeException('Enter your date of birth and choose a gender.');
            if (strtotime($dob) === false || strtotime($dob) > strtotime('-18 years')) throw new RuntimeException('HeartLink is for adults aged 18 and over.');
            $name = trim((string)($pending['name'] ?? ''));
            if (mb_strlen($name) < 2) $name = strstr($pending['email'],'@',true) ?: 'HeartLink member';
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT id,name,role,status FROM users WHERE email=? FOR UPDATE');
            $q->execute([$pending['email']]); $u = $q->fetch();
            if ($u) {
                if ($u['status'] !== 'active') throw new RuntimeException('This HeartLink account is not active.');
                $newId = (int)$u['id']; $name = (string)$u['name'];
            } else {
                $q = $pdo->prepare('INSERT INTO users(name,email,password_hash,date_of_birth,gender) VALUES(?,?,?,?,?)');
                $q->execute([$name,$pending['email'],password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT),$dob,$gender]);
                $newId = (int)$pdo->lastInsertId();
                $pdo->prepare('INSERT INTO wallets(user_id,coins) VALUES(?,100)')->execute([$newId]);
                $u = ['role'=>'member'];
            }
            $pdo->prepare("INSERT INTO oauth_accounts(provider,provider_subject,user_id,email) VALUES('google',?,?,?)")->execute([$pending['sub'],$newId,$pending['email']]);
            $pdo->commit();
            unset($_SESSION['pending_google']);
            session_regenerate_id(true);
            $adminEmail = strtolower(trim((string)(getenv('ADMIN_EMAIL') ?: '')));
            $role = ($adminEmail !== '' && hash_equals($adminEmail,$pending['email'])) ? 'admin' : ($u['role'] ?? 'member');
            $_SESSION['user'] = ['id'=>$newId,'name'=>$name,'role'=>$role];
            flash('Welcome to HeartLink. Your Google account is connected.');
            go('?page=discover');
        }

        /*
        | REGISTER
        */

        if ($action === 'register') {

            $name = trim($_POST['name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $pass = $_POST['password'] ?? '';
            $dob = $_POST['date_of_birth'] ?? '';
            $gender = $_POST['gender'] ?? '';

            if (
                mb_strlen($name) < 2 ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                strlen($pass) < 10 ||
                !$dob ||
                !$gender
            ) {
                throw new RuntimeException(
                    'Complete all fields. Password must be at least 10 characters.'
                );
            }

            if (
                strtotime($dob) === false ||
                strtotime($dob) > strtotime('-18 years')
            ) {
                throw new RuntimeException(
                    'HeartLink is for adults aged 18 and over.'
                );
            }

            $s = $pdo->prepare(
                'INSERT INTO users
                (name,email,password_hash,date_of_birth,gender)
                VALUES(?,?,?,?,?)'
            );

            $s->execute([
                $name,
                $email,
                password_hash($pass, PASSWORD_DEFAULT),
                $dob,
                $gender
            ]);

            $newUserId = (int)$pdo->lastInsertId();

            $pdo->prepare(
                'INSERT INTO wallets(user_id,coins) VALUES(?,100)'
            )->execute([$newUserId]);

            session_regenerate_id(true);

            $_SESSION['user'] = [
                'id' => $newUserId,
                'name' => $name,
                'role' => 'member'
            ];

            flash('Welcome to HeartLink. Your account is ready.');

            go('?page=discover');
        }

        /*
        | LOGIN
        */

        if ($action === 'login') {

            $s = $pdo->prepare(
                'SELECT id,name,password_hash,role
                 FROM users
                 WHERE email=? AND status="active"'
            );

            $s->execute([
                strtolower(trim($_POST['email'] ?? ''))
            ]);

            $u = $s->fetch();

            if (
                !$u ||
                !password_verify(
                    $_POST['password'] ?? '',
                    $u['password_hash']
                )
            ) {
                throw new RuntimeException(
                    'Email or password is incorrect.'
                );
            }

            session_regenerate_id(true);

            $configuredAdmin = strtolower(trim((string)(getenv('ADMIN_EMAIL') ?: '')));
            $loginEmail = strtolower(trim((string)($_POST['email'] ?? '')));
            $sessionRole = ($configuredAdmin !== '' && hash_equals($configuredAdmin, $loginEmail))
                ? 'admin'
                : $u['role'];

            $_SESSION['user'] = [
                'id' => (int)$u['id'],
                'name' => $u['name'],
                'role' => $sessionRole
            ];

            go('?page=discover');
        }

        /*
        | LOGOUT
        */


        /* ADMIN: add gift coins to a member with an audit record. */
        if ($action === 'admin_add_coins') {
            require_admin();
            $memberId = (int)($_POST['member_id'] ?? 0);
            $coinsToAdd = filter_var($_POST['coins'] ?? null, FILTER_VALIDATE_INT);
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($memberId < 1 || $coinsToAdd === false || $coinsToAdd < 1 || $coinsToAdd > 1000000) throw new RuntimeException('Enter a coin amount between 1 and 1,000,000.');
            if ($reason === '' || mb_strlen($reason) > 255) throw new RuntimeException('Enter a reason of up to 255 characters.');
            if ($memberId === (int)user()['id']) throw new RuntimeException('You cannot use this form to credit your own admin account.');
            $pdo->beginTransaction();
            $memberCheck = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='member' AND status='active' FOR UPDATE");
            $memberCheck->execute([$memberId]);
            if (!$memberCheck->fetch()) throw new RuntimeException('Active member account not found.');
            $pdo->prepare('INSERT INTO wallets(user_id,coins) VALUES(?,?) ON DUPLICATE KEY UPDATE coins=coins+VALUES(coins)')->execute([$memberId, $coinsToAdd]);
            $pdo->prepare('INSERT INTO admin_coin_adjustments(admin_user_id,member_user_id,coins_added,reason) VALUES(?,?,?,?)')->execute([user()['id'], $memberId, $coinsToAdd, $reason]);
            $pdo->commit();
            flash(number_format($coinsToAdd) . ' gift coins added to member #' . $memberId . '.');
            go('?page=admin');
        }

        if ($action === 'buy_package') {
            require_login();
            $code = (string)($_POST['package_code'] ?? '');
            $pkg = $heartlinkPackages[$code] ?? null;
            if (!$pkg) throw new RuntimeException('Please select a valid package.');
            $q = $pdo->prepare('SELECT email FROM users WHERE id=?');
            $q->execute([user()['id']]);
            $email = (string)$q->fetchColumn();
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Your account email is invalid.');
            $reference = 'HL-' . strtoupper(bin2hex(random_bytes(16)));
            $pdo->prepare("INSERT INTO payment_transactions(user_id,reference,package_code,amount_kobo,currency,status) VALUES(?,?,?,?,'NGN','pending')")
                ->execute([user()['id'], $reference, $code, $pkg['amount']]);
            try {
                $base = rtrim(getenv('APP_URL') ?: 'https://heartlink-l08i.onrender.com', '/');
                $response = paystack_request('POST', '/transaction/initialize', [
                    'email'=>$email, 'amount'=>(int)$pkg['amount'], 'currency'=>'NGN',
                    'reference'=>$reference, 'callback_url'=>$base . '/?page=payment_return',
                    'metadata'=>['app'=>'HeartLink','user_id'=>(int)user()['id'],'package_code'=>$code]
                ]);
                $url = (string)($response['data']['authorization_url'] ?? '');
                if (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://')) throw new RuntimeException('Paystack did not return a secure checkout URL.');
                go($url);
            } catch (Throwable $ex) {
                $pdo->prepare("UPDATE payment_transactions SET status='failed' WHERE reference=? AND status='pending'")->execute([$reference]);
                throw $ex;
            }
        }

        if ($action === 'logout') {

            $_SESSION = [];

            session_regenerate_id(true);

            go();
        }

        /*
        | SAVE PROFILE
        */

        if ($action === 'save_profile') {

            require_login();

            $s = $pdo->prepare(
                'INSERT INTO profiles
                (user_id,headline,bio,location,interests)
                VALUES(?,?,?,?,?)
                ON DUPLICATE KEY UPDATE
                headline=VALUES(headline),
                bio=VALUES(bio),
                location=VALUES(location),
                interests=VALUES(interests)'
            );

            $s->execute([
                user()['id'],
                trim($_POST['headline'] ?? ''),
                trim($_POST['bio'] ?? ''),
                trim($_POST['location'] ?? ''),
                trim($_POST['interests'] ?? '')
            ]);

            flash('Profile saved.');

            go('?page=profile');
        }

        /*
        | SEND REAL-MEMBER MESSAGE
        */
        if ($action === 'send_real_message') {
            require_login();
            $recipientId=(int)($_POST['recipient_id'] ?? 0);
            $message=trim((string)($_POST['message'] ?? ''));
            if ($recipientId<1 || $recipientId===(int)user()['id']) throw new RuntimeException('Choose a valid member.');
            if ($message==='' || mb_strlen($message)>1500) throw new RuntimeException('Enter a message up to 1,500 characters.');
            $member=$pdo->prepare("SELECT id FROM users WHERE id=? AND status='active' AND role='member'");
            $member->execute([$recipientId]);
            if (!$member->fetch()) throw new RuntimeException('That member is not available.');
            $sub=active_subscription($pdo,(int)user()['id']);
            $limit=chat_daily_limit($sub);
            $count=$pdo->prepare("SELECT COUNT(*) FROM real_messages WHERE sender_id=? AND created_at>=UTC_DATE() AND created_at<UTC_DATE()+INTERVAL 1 DAY");
            $count->execute([user()['id']]);
            $sent=(int)$count->fetchColumn();
            if ($sent >= $limit) {
                throw new RuntimeException('You have reached today’s '.$limit.' message limit. Upgrade your membership for more chat messages.');
            }
            $one=min((int)user()['id'],$recipientId);
            $two=max((int)user()['id'],$recipientId);
            $pdo->prepare("INSERT INTO real_chats(user_one_id,user_two_id) VALUES(?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)")->execute([$one,$two]);
            $chatId=(int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO real_messages(chat_id,sender_id,body) VALUES(?,?,?)")->execute([$chatId,user()['id'],$message]);
            go('?page=member_chat&id='.$recipientId);
        }

        /*
        | SEND AI MESSAGE
        */

        if ($action === 'send_ai') {

            require_login();

            $aiId = (int)($_POST['personality_id'] ?? 0);
            $msg = trim($_POST['message'] ?? '');

            if ($msg === '' || mb_strlen($msg) > 1500) {
                throw new RuntimeException(
                    'Enter a message up to 1,500 characters.'
                );
            }

            $q = $pdo->prepare(
                'SELECT id FROM ai_personalities
                 WHERE id=? AND active=1'
            );

            $q->execute([$aiId]);

            if (!$q->fetch()) {
                throw new RuntimeException(
                    'AI personality not available.'
                );
            }

            $pdo->beginTransaction();

            /* Serialize each member's AI sends so simultaneous requests cannot bypass the daily cap. */
            $userLock = $pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
            $userLock->execute([user()['id']]);
            if (!$userLock->fetch()) throw new RuntimeException('Your account could not be verified.');

            $subscription = active_subscription($pdo, (int)user()['id']);
            $aiLimit = ai_daily_limit($subscription);
            $usage = $pdo->prepare("SELECT COUNT(*) FROM ai_messages m INNER JOIN ai_chats c ON c.id=m.chat_id WHERE c.user_id=? AND m.sender_type='user' AND m.created_at>=UTC_DATE() AND m.created_at<UTC_DATE()+INTERVAL 1 DAY");
            $usage->execute([user()['id']]);
            $aiSent = (int)$usage->fetchColumn();
            if ($aiSent >= $aiLimit) {
                throw new RuntimeException('You have used all '.$aiLimit.' AI messages available today. Your AI allowance resets at midnight UTC. Upgrade your membership for a higher limit.');
            }

            $s = $pdo->prepare(
                'INSERT INTO ai_chats
                (user_id,personality_id,created_at)
                VALUES(?,?,NOW())
                ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)'
            );

            $s->execute([user()['id'], $aiId]);

            $chatId = (int)$pdo->lastInsertId();

            $s = $pdo->prepare(
                'INSERT INTO ai_messages
                (chat_id,sender_type,body)
                VALUES(?,?,?)'
            );

            $s->execute([$chatId, 'user', $msg]);

            $pdo->commit();

            $reply = ai_reply(
                $pdo,
                $aiId,
                (int)user()['id'],
                $msg
            );

            $s = $pdo->prepare(
                'INSERT INTO ai_messages
                (chat_id,sender_type,body)
                VALUES(?,?,?)'
            );

            $s->execute([$chatId, 'ai', $reply]);

            go('?page=chat&id=' . $aiId);
        }

        /*
        | SEND VIRTUAL GIFT
        */

        if ($action === 'send_gift') {

            require_login();

            $giftId = (int)($_POST['gift_id'] ?? 0);
            $to = (int)($_POST['to_user_id'] ?? 0);

            $pdo->beginTransaction();

            $g = $pdo->prepare(
                'SELECT id,name,coin_cost
                 FROM gifts
                 WHERE id=? AND active=1
                 FOR UPDATE'
            );

            $g->execute([$giftId]);

            $gift = $g->fetch();

            if (!$gift || $to === (int)user()['id']) {
                throw new RuntimeException(
                    'Gift or recipient is invalid.'
                );
            }

            $w = $pdo->prepare(
                'SELECT coins FROM wallets
                 WHERE user_id=?
                 FOR UPDATE'
            );

            $w->execute([user()['id']]);

            $wallet = $w->fetch();

            if (
                !$wallet ||
                $wallet['coins'] < $gift['coin_cost']
            ) {
                throw new RuntimeException(
                    'Not enough gift coins. Purchase coins when payments are enabled.'
                );
            }

            $pdo->prepare(
                'UPDATE wallets
                 SET coins=coins-?
                 WHERE user_id=?'
            )->execute([
                $gift['coin_cost'],
                user()['id']
            ]);

            $pdo->prepare(
                'INSERT INTO gift_transactions
                (sender_id,recipient_id,gift_id,coins_spent)
                VALUES(?,?,?,?)'
            )->execute([
                user()['id'],
                $to,
                $giftId,
                $gift['coin_cost']
            ]);

            $pdo->commit();

            flash('Gift sent.');

            go('?page=discover');
        }

    } catch (Throwable $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('HeartLink application error: ' . $ex->getMessage());

        $notice = $ex instanceof PDOException &&
                  $ex->getCode() === '23000'
            ? 'That email is already registered.'
            : $ex->getMessage();
    }
}

/*
|--------------------------------------------------------------------------
| PAGE LAYOUT
|--------------------------------------------------------------------------
*/

function layout_start(string $title, string $notice = ''): void {

    $u = user();

    echo '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">

<meta name="description" content="HeartLink — meaningful connections, real people and clearly labelled AI companions.">

<title>' . e($title) . ' · HeartLink</title>

<style>

:root{
--bg:#090909;
--panel:#151515;
--gold:#d7ad52;
--muted:#aaa;
--line:#333;
}

*{
box-sizing:border-box;
}

body{
margin:0;
background:var(--bg);
color:#f6f2e8;
font:16px system-ui,Arial;
}

a{
color:var(--gold);
text-decoration:none;
}

.nav{
display:flex;
justify-content:space-between;
align-items:center;
padding:18px max(5%,calc((100% - 1100px)/2));
border-bottom:1px solid var(--line);
gap:12px;
flex-wrap:wrap;
}

.brand{
font-size:24px;
font-weight:800;
color:var(--gold);
letter-spacing:.5px;
}

.links{
display:flex;
gap:16px;
align-items:center;
flex-wrap:wrap;
}

.wrap{
max-width:1100px;
margin:auto;
padding:28px 18px;
}

.hero{
padding:50px 24px;
background:linear-gradient(120deg,#1d1a12,#101010);
border:1px solid #4b3b1c;
border-radius:20px;
}

.hero h1{
font-size:clamp(34px,6vw,58px);
margin:0 0 12px;
}

.gold{
color:var(--gold);
}

.grid{
display:grid;
grid-template-columns:repeat(auto-fit,minmax(230px,1fr));
gap:16px;
}

.card{
background:var(--panel);
border:1px solid var(--line);
border-radius:16px;
padding:18px;
}

.muted{
color:var(--muted);
}

input,textarea,select{
width:100%;
padding:13px;
margin:7px 0 14px;
background:#090909;
border:1px solid #444;
border-radius:9px;
color:#fff;
}

button,.btn{
display:inline-block;
background:var(--gold);
color:#17120a;
border:0;
border-radius:9px;
padding:12px 18px;
font-weight:750;
cursor:pointer;
}

.btn2{
background:transparent;
border:1px solid var(--gold);
color:var(--gold);
}

label{
font-size:14px;
color:#ddd;
}

.notice{
padding:13px;
background:#272113;
border:1px solid #80632c;
border-radius:10px;
margin-bottom:18px;
}

.pill{
font-size:12px;
border:1px solid var(--gold);
color:var(--gold);
padding:3px 8px;
border-radius:20px;
}

.avatar{
height:115px;
width:115px;
border-radius:50%;
display:grid;
place-items:center;
background:#302717;
color:var(--gold);
font-size:42px;
margin-bottom:12px;
}

.chat{
max-width:760px;
margin:auto;
}

.bubble{
padding:12px 15px;
border-radius:13px;
margin:9px 0;
max-width:85%;
white-space:pre-wrap;
}

.mine{
background:#49391c;
margin-left:auto;
}

.theirs{
background:#252525;
}

.foot{
padding:30px;
text-align:center;
color:#888;
border-top:1px solid var(--line);
margin-top:50px;
}

form.inline{
display:inline;
}

small{
color:#aaa;
}

</style>
</head>

<body>

<nav class="nav">

<a class="brand" href="?">♥ HeartLink</a>

<div class="links">

<a href="?page=discover">Discover</a>

' . ($u
    ? '<a href="?page=profile">My profile</a>
       <a href="?page=wallet">Wallet</a>
       ' . (($u['role'] ?? '') === 'admin' ? '<a href="?page=admin">Admin</a>' : '') . '

       <form class="inline" method="post">
       <input type="hidden" name="csrf" value="' . e(csrf()) . '">
       <input type="hidden" name="action" value="logout">
       <button class="btn2">Log out</button>
       </form>'

    : '<a href="?page=login">Log in</a>
       <a class="btn" href="?page=register">Join free</a>'
) . '

</div>
</nav>

<main class="wrap">

' . ($notice ? '<div class="notice">' . e($notice) . '</div>' : '');
}

function layout_end(): void {

    echo '</main>

<footer class="foot">
© ' . date('Y') . ' HeartLink · Real people. Clearly labelled AI companions. Adults 18+.
</footer>

</body>
</html>';
}

/*
|--------------------------------------------------------------------------
| WEBSITE PAGES
|--------------------------------------------------------------------------
*/

/* Run page access checks before layout_start() sends HTML. */
$loginRequiredPages = ['discover', 'chat', 'member_chat', 'profile', 'wallet'];
if (in_array($page, $loginRequiredPages, true)) {
    require_login();
}
if ($page === 'admin') {
    require_admin();
}

layout_start(ucfirst($page), $notice);

/*
| HOME
*/

if ($page === 'home') {

    echo '
<section class="hero">

<span class="pill">WORLDWIDE DATING</span>

<h1>
Make a connection.<br>
<span class="gold">Feel the possibility.</span>
</h1>

<p class="muted">
Meet real people, discover shared interests and enjoy conversations
with clearly identified AI personalities.
</p>

<a class="btn" href="?page=register">
Create your free account
</a>

<a class="btn btn2" href="?page=discover">
Explore HeartLink
</a>

</section>

<h2>One community, two ways to connect</h2>

<div class="grid">

<article class="card">
<h3>Real members</h3>
<p class="muted">
Create your profile, discover people and build genuine relationships.
</p>
</article>

<article class="card">
<h3>AI personalities <span class="pill">AI</span></h3>
<p class="muted">
Chat with disclosed AI companions for icebreakers, practice and entertainment.
</p>
</article>

<article class="card">
<h3>Gifts and premium</h3>
<p class="muted">
Celebrate connections with virtual gifts and optional premium features.
</p>
</article>

</div>';
}

/*
| REGISTER
*/

elseif ($page === 'register') {

    echo '
<div class="card" style="max-width:520px;margin:auto">

<h1>Join HeartLink</h1>

<p><a class="btn" style="display:block;text-align:center" href="?page=google_start">Continue with Google</a></p>
<p class="muted" style="text-align:center">or register with email</p>

<form method="post">

<input type="hidden" name="csrf" value="' . e(csrf()) . '">

<input type="hidden" name="action" value="register">

<label>Display name</label>
<input name="name" maxlength="80" required>

<label>Email</label>
<input type="email" name="email" required>

<label>Password (10+ characters)</label>
<input type="password" name="password" minlength="10" required>

<label>Date of birth (18+ only)</label>
<input type="date" name="date_of_birth" required>

<label>Gender</label>

<select name="gender" required>
<option value="">Choose</option>
<option>Woman</option>
<option>Man</option>
<option>Non-binary</option>
<option>Prefer not to say</option>
</select>

<button>Create account</button>

</form>

<small>
By joining, you agree to follow HeartLink safety rules and community standards.
</small>

</div>';
}

/*
| COMPLETE GOOGLE REGISTRATION
*/

elseif ($page === 'google_complete') {
    $pending = $_SESSION['pending_google'] ?? null;
    if (!is_array($pending) || empty($pending['email'])) {
        echo '<div class="card">Your Google registration session expired. <a href="?page=register">Start again</a>.</div>';
    } else {
        echo '<div class="card" style="max-width:520px;margin:auto">
        <h1>Complete your HeartLink profile</h1>
        <p>Google verified your email: <strong>' . e($pending['email']) . '</strong></p>
        <p>HeartLink is for adults aged 18 and over. Complete these details to finish registration.</p>
        <form method="post">
        <input type="hidden" name="csrf" value="' . e(csrf()) . '">
        <input type="hidden" name="action" value="google_complete">
        <label>Date of birth (18+ only)</label><input type="date" name="date_of_birth" required>
        <label>Gender</label><select name="gender" required><option value="">Choose</option><option>Woman</option><option>Man</option><option>Non-binary</option><option>Prefer not to say</option></select>
        <button type="submit">Complete registration</button>
        </form></div>';
    }
}

/*
| LOGIN
*/

elseif ($page === 'login') {

    echo '
<div class="card" style="max-width:480px;margin:auto">

<h1>Welcome back</h1>

<p><a class="btn" style="display:block;text-align:center" href="?page=google_start">Continue with Google</a></p>
<p class="muted" style="text-align:center">or sign in with email</p>

<form method="post">

<input type="hidden" name="csrf" value="' . e(csrf()) . '">

<input type="hidden" name="action" value="login">

<label>Email</label>
<input type="email" name="email" required>

<label>Password</label>
<input type="password" name="password" required>

<button>Log in</button>

</form>

</div>';
}

/*
| DISCOVER
*/

elseif ($page === 'discover') {

    require_login();

    $real = $pdo->prepare(
        'SELECT u.id,u.name,p.headline,p.bio,p.location,p.interests
         FROM users u
         LEFT JOIN profiles p ON p.user_id=u.id
         WHERE u.status="active"
         AND u.id<>?
         ORDER BY u.created_at DESC
         LIMIT 30'
    );

    $real->execute([user()['id']]);

    $ais = $pdo->query(
        'SELECT id,display_name,bio,interests
         FROM ai_personalities
         WHERE active=1
         ORDER BY id'
    )->fetchAll();

    echo '
<h1>Discover <span class="gold">connections</span></h1>

<p class="muted">
AI profiles are labelled. Real members are people who registered on HeartLink.
</p>

<h2>AI personalities</h2>

<div class="grid">';

    foreach ($ais as $a) {

        echo '
<article class="card">

<div class="avatar">✦</div>

<span class="pill">AI PERSONALITY</span>

<h3>' . e($a['display_name']) . '</h3>

<p class="muted">' . e($a['bio']) . '</p>

<small>' . e($a['interests']) . '</small>

<p>
<a class="btn" href="?page=chat&id=' . (int)$a['id'] . '">
Chat with AI
</a>
</p>

</article>';
    }

    echo '
</div>

<h2>Real members</h2>

<div class="grid">';

    foreach ($real as $r) {

        echo '
<article class="card">

<div class="avatar">♥</div>

<span class="pill">REAL MEMBER</span>

<h3>' . e($r['name']) . '</h3>

<p>' . e($r['headline'] ?? 'New to HeartLink') . '</p>

<p class="muted">' . e($r['bio'] ?? '') . '</p>

<small>' . e($r['location'] ?? '') . '</small>

<p><a class="btn" href="?page=member_chat&id=' . (int)$r['id'] . '">Message member</a></p>

</article>';
    }

    if (!$real->rowCount()) {

        echo '
<p class="muted">
New real-member profiles will appear here as people join and complete their profiles.
</p>';
    }

    echo '</div>';
}

/*
| AI CHAT
*/

elseif ($page === 'chat') {

    require_login();

    $id = (int)($_GET['id'] ?? 0);

    $s = $pdo->prepare(
        'SELECT * FROM ai_personalities
         WHERE id=? AND active=1'
    );

    $s->execute([$id]);

    $a = $s->fetch();

    if (!$a) {

        echo '<p>AI personality not found.</p>';

    } else {

        $s = $pdo->prepare(
            'SELECT c.id
             FROM ai_chats c
             WHERE c.user_id=? AND c.personality_id=?'
        );

        $s->execute([user()['id'], $id]);

        $chat = $s->fetch();

        $messages = [];
        $subscription = active_subscription($pdo, (int)user()['id']);
        $aiLimit = ai_daily_limit($subscription);
        $usage = $pdo->prepare("SELECT COUNT(*) FROM ai_messages m INNER JOIN ai_chats c ON c.id=m.chat_id WHERE c.user_id=? AND m.sender_type='user' AND m.created_at>=UTC_DATE() AND m.created_at<UTC_DATE()+INTERVAL 1 DAY");
        $usage->execute([user()['id']]);
        $aiSent = (int)$usage->fetchColumn();

        if ($chat) {

            $q = $pdo->prepare(
                'SELECT sender_type,body,created_at
                 FROM ai_messages
                 WHERE chat_id=?
                 ORDER BY id DESC
                 LIMIT 50'
            );

            $q->execute([$chat['id']]);

            $messages = array_reverse($q->fetchAll());
        }

        echo '
<div class="chat">

<a href="?page=discover">← Discover</a>

<h1>' . e($a['display_name']) . ' <span class="pill">AI</span></h1>

<p class="muted">
You are chatting with an AI personality, not a human member.
</p>

<div class="card">
<p class="muted">AI messages today: ' . $aiSent . ' of ' . $aiLimit . ' · Resets at midnight UTC · <a href="?page=wallet">Upgrade membership</a></p>';

        foreach ($messages as $m) {

            echo '
<div class="bubble ' .
                ($m['sender_type'] === 'user' ? 'mine' : 'theirs') .
                '">

<small>' .
                ($m['sender_type'] === 'user' ? 'You' : 'AI personality') .
                '</small>

<br>' . nl2br(e($m['body'])) . '

</div>';
        }

        echo '
<form method="post">

<input type="hidden" name="csrf" value="' . e(csrf()) . '">

<input type="hidden" name="action" value="send_ai">

<input type="hidden" name="personality_id" value="' . $id . '">

<textarea
name="message"
rows="3"
maxlength="1500"
placeholder="Write a message..."
required></textarea>

<button>Send message</button>

</form>

</div>
</div>';
    }
}

/*
| REAL MEMBER CHAT
*/
elseif ($page === 'member_chat') {
    require_login();
    $recipientId=(int)($_GET['id'] ?? 0);
    $q=$pdo->prepare("SELECT id,name FROM users WHERE id=? AND status='active' AND role='member'");
    $q->execute([$recipientId]);
    $recipient=$q->fetch();
    if (!$recipient || $recipientId===(int)user()['id']) {
        echo '<p>Member not found.</p>';
    } else {
        $one=min((int)user()['id'],$recipientId);
        $two=max((int)user()['id'],$recipientId);
        $q=$pdo->prepare("SELECT id FROM real_chats WHERE user_one_id=? AND user_two_id=?");
        $q->execute([$one,$two]);
        $chat=$q->fetch();
        $messages=[];
        if ($chat) {
            $q=$pdo->prepare("SELECT m.sender_id,m.body,m.created_at,u.name FROM real_messages m JOIN users u ON u.id=m.sender_id WHERE m.chat_id=? ORDER BY m.id DESC LIMIT 100");
            $q->execute([$chat['id']]);
            $messages=array_reverse($q->fetchAll());
        }
        $sub=active_subscription($pdo,(int)user()['id']);
        $limit=chat_daily_limit($sub);
        $q=$pdo->prepare("SELECT COUNT(*) FROM real_messages WHERE sender_id=? AND created_at>=UTC_DATE() AND created_at<UTC_DATE()+INTERVAL 1 DAY");
        $q->execute([user()['id']]);
        $sent=(int)$q->fetchColumn();
        echo '<div class="chat"><a href="?page=discover">← Discover</a><h1>Chat with '.e($recipient['name']).'</h1><p class="muted">Real HeartLink member · Be respectful. Never share passwords or payment details.</p><div class="card"><p class="muted">Today: '.$sent.' of '.($limit>=1000000?'unlimited':$limit).' messages used · <a href="?page=wallet">Upgrade membership</a></p>';
        foreach ($messages as $m) {
            echo '<div class="bubble '.((int)$m['sender_id']===(int)user()['id']?'mine':'theirs').'"><small>'.e($m['name']).' · '.e($m['created_at']).'</small><br>'.nl2br(e($m['body'])).'</div>';
        }
        if ($sent >= $limit) {
            echo '<p class="notice">You have reached your daily message allowance. <a href="?page=wallet">Choose a Premium plan</a> to continue messaging.</p>';
        } else {
            echo '<form method="post"><input type="hidden" name="csrf" value="'.e(csrf()).'"><input type="hidden" name="action" value="send_real_message"><input type="hidden" name="recipient_id" value="'.$recipientId.'"><textarea name="message" rows="3" maxlength="1500" placeholder="Write a message..." required></textarea><button type="submit">Send message</button></form>';
        }
        echo '</div></div>';
    }
}

/*
| PROFILE
*/

elseif ($page === 'profile') {

    require_login();

    $s = $pdo->prepare(
        'SELECT * FROM profiles WHERE user_id=?'
    );

    $s->execute([user()['id']]);

    $p = $s->fetch() ?: [];

    echo '
<div class="card" style="max-width:650px;margin:auto">

<h1>Your profile</h1>

<form method="post">

<input type="hidden" name="csrf" value="' . e(csrf()) . '">

<input type="hidden" name="action" value="save_profile">

<label>Headline</label>

<input
name="headline"
maxlength="140"
value="' . e($p['headline'] ?? '') . '">

<label>About you</label>

<textarea name="bio" rows="5" maxlength="2000">' .
e($p['bio'] ?? '') .
'</textarea>

<label>Country / city</label>

<input
name="location"
maxlength="120"
value="' . e($p['location'] ?? '') . '">

<label>Interests</label>

<input
name="interests"
maxlength="500"
value="' . e($p['interests'] ?? '') . '">

<button>Save profile</button>

</form>

</div>';
}

/*
| WALLET
*/

elseif ($page === 'wallet') {

    require_login();

    $s = $pdo->prepare(
        'SELECT coins FROM wallets WHERE user_id=?'
    );

    $s->execute([user()['id']]);

    $w = $s->fetch();
    $membership=active_subscription($pdo,(int)user()['id']);
    $dailyLimit=chat_daily_limit($membership);
    $membershipName=$membership ? match($membership['plan_code']) {
        'premium_daily'=>'Daily Premium',
        'premium_weekly'=>'Weekly Premium',
        'premium_monthly'=>'Monthly Premium',
        'premium_yearly'=>'Annual Premium',
        default=>'Premium'
    } : 'Free membership';

    echo '
<div class="card">
<h2>Your membership: <span class="gold">' . e($membershipName) . '</span></h2>
<p class="muted">' . ($membership ? 'Active until ' . e($membership['ends_at']) : 'You are currently on the free plan.') . ' · Daily real-member text limit: ' . ($dailyLimit>=1000000?'Unlimited':$dailyLimit) . '</p>

<h1>Wallet</h1>

<p>
Gift coins:
<strong class="gold">' .
(int)($w['coins'] ?? 0) .
'</strong>
</p>

<p class="muted">
Buy gift coins or subscribe to HeartLink Premium securely with Paystack. Your account is updated only after payment verification.
</p>

<h2>Buy gift coins</h2>
<div class="grid">
<div class="card"><h3>500 Gift Coins</h3><p class="gold"><strong>₦2,000</strong></p><form method="post"><input type="hidden" name="csrf" value="' . e(csrf()) . '"><input type="hidden" name="action" value="buy_package"><input type="hidden" name="package_code" value="coins_500"><button type="submit">Pay with Paystack</button></form></div>
<div class="card"><h3>1,500 Gift Coins</h3><p class="gold"><strong>₦5,000</strong></p><form method="post"><input type="hidden" name="csrf" value="' . e(csrf()) . '"><input type="hidden" name="action" value="buy_package"><input type="hidden" name="package_code" value="coins_1500"><button type="submit">Pay with Paystack</button></form></div>
<div class="card"><h3>4,000 Gift Coins</h3><p class="gold"><strong>₦12,000</strong></p><form method="post"><input type="hidden" name="csrf" value="' . e(csrf()) . '"><input type="hidden" name="action" value="buy_package"><input type="hidden" name="package_code" value="coins_4000"><button type="submit">Pay with Paystack</button></form></div>
</div>
<h2>HeartLink Premium Chat Membership</h2>
<p class="muted">Premium plans increase your daily real-member text-message allowance. Your membership starts after Paystack confirms payment. Plans extend any current active membership.</p>
<div class="grid">
<div class="card"><h3>Daily Premium</h3><p class="gold"><strong>₦300 / 1 day</strong></p><p>30 real-member messages daily.</p><form method="post"><input type="hidden" name="csrf" value="' . e(csrf()) . '"><input type="hidden" name="action" value="buy_package"><input type="hidden" name="package_code" value="premium_daily"><button type="submit">Subscribe with Paystack</button></form></div>
<div class="card"><h3>Weekly Premium</h3><p class="gold"><strong>₦1,000 / 7 days</strong></p><p>75 real-member messages daily.</p><form method="post"><input type="hidden" name="csrf" value="' . e(csrf()) . '"><input type="hidden" name="action" value="buy_package"><input type="hidden" name="package_code" value="premium_weekly"><button type="submit">Subscribe with Paystack</button></form></div>
<div class="card"><h3>Monthly Premium</h3><p class="gold"><strong>₦3,000 / 30 days</strong></p><p>150 real-member messages daily.</p><form method="post"><input type="hidden" name="csrf" value="' . e(csrf()) . '"><input type="hidden" name="action" value="buy_package"><input type="hidden" name="package_code" value="premium_monthly"><button type="submit">Subscribe with Paystack</button></form></div>
<div class="card"><h3>Annual Premium</h3><p class="gold"><strong>₦30,000 / 365 days</strong></p><p>Unlimited real-member text messages.</p><form method="post"><input type="hidden" name="csrf" value="' . e(csrf()) . '"><input type="hidden" name="action" value="buy_package"><input type="hidden" name="package_code" value="premium_yearly"><button type="submit">Subscribe with Paystack</button></form></div>
</div>

<h2>Available gifts</h2>

<div class="grid">';

    foreach ($pdo->query(
        'SELECT * FROM gifts WHERE active=1'
    ) as $g) {

        echo '
<div class="card">

<h3>' . e($g['name']) . '</h3>

<p>' . (int)$g['coin_cost'] . ' coins</p>

</div>';
    }

    echo '
</div>
</div>';
}

/*
| ADMIN USER DIRECTORY
*/

elseif ($page === 'admin') {
    require_admin();

    $search = trim((string)($_GET['q'] ?? ''));
    $pageNo = max(1, (int)($_GET['p'] ?? 1));
    $perPage = 50;
    $offset = ($pageNo - 1) * $perPage;

    $where = '';
    $params = [];
    if ($search !== '') {
        $where = ' WHERE u.name LIKE ? OR u.email LIKE ? OR CAST(u.id AS CHAR) LIKE ? ';
        $term = '%' . $search . '%';
        $params = [$term, $term, $term];
    }

    $count = $pdo->prepare('SELECT COUNT(*) FROM users u' . $where);
    $count->execute($params);
    $totalUsers = (int)$count->fetchColumn();
    $totalPages = max(1, (int)ceil($totalUsers / $perPage));

    $sql = "SELECT u.id,u.name,u.email,u.role,u.status,u.gender,u.date_of_birth,
                   p.headline,p.bio,p.location,p.interests,
                   COALESCE(w.coins,0) AS coins,
                   (SELECT s.plan_code FROM subscriptions s
                    WHERE s.user_id=u.id AND s.status='active'
                      AND s.starts_at<=UTC_TIMESTAMP() AND s.ends_at>UTC_TIMESTAMP()
                    ORDER BY s.ends_at DESC LIMIT 1) AS active_plan,
                   (SELECT s.ends_at FROM subscriptions s
                    WHERE s.user_id=u.id AND s.status='active'
                      AND s.starts_at<=UTC_TIMESTAMP() AND s.ends_at>UTC_TIMESTAMP()
                    ORDER BY s.ends_at DESC LIMIT 1) AS membership_ends
            FROM users u
            LEFT JOIN profiles p ON p.user_id=u.id
            LEFT JOIN wallets w ON w.user_id=u.id
            {$where}
            ORDER BY u.id DESC
            LIMIT {$perPage} OFFSET {$offset}";
    $list = $pdo->prepare($sql);
    $list->execute($params);
    $members = $list->fetchAll();

    echo '<h1>HeartLink Administration</h1>
    <p class="muted">Member directory and account overview. Passwords and private authentication credentials are never displayed.</p>
    <div class="grid">
      <div class="card"><h3>Total registered accounts</h3><p class="gold"><strong>' . number_format($totalUsers) . '</strong></p></div>
      <div class="card"><h3>Directory page</h3><p class="gold"><strong>' . $pageNo . ' / ' . $totalPages . '</strong></p></div>
    </div>
    <form method="get" class="card" style="margin:16px 0">
      <input type="hidden" name="page" value="admin">
      <label>Search by member name, email or account ID</label>
      <input name="q" value="' . e($search) . '" placeholder="Search members...">
      <button type="submit">Search</button>
      <a class="btn btn2" href="?page=admin">Clear</a>
    </form>';

    if (!$members) {
        echo '<div class="card">No members found.</div>';
    }

    foreach ($members as $m) {
        $plan = $m['active_plan'] ? ucfirst(str_replace('_', ' ', (string)$m['active_plan'])) : 'Free';
        echo '<div class="card" style="margin:12px 0">
          <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
            <h2>' . e($m['name']) . ' <small>#' . (int)$m['id'] . '</small></h2>
            <span class="pill">' . e($m['role']) . '</span>
          </div>
          <p><strong>Email:</strong> ' . e($m['email']) . '</p>
          <p><strong>Account status:</strong> ' . e($m['status']) . ' · <strong>Gender:</strong> ' . e($m['gender'] ?? 'Not provided') . ' · <strong>Date of birth:</strong> ' . e($m['date_of_birth'] ?? 'Not provided') . '</p>
          <p><strong>Location:</strong> ' . e($m['location'] ?? 'Not provided') . '</p>
          <p><strong>Headline:</strong> ' . e($m['headline'] ?? 'Not provided') . '</p>
          <p><strong>About:</strong> ' . nl2br(e($m['bio'] ?? '')) . '</p>
          <p><strong>Interests:</strong> ' . e($m['interests'] ?? 'Not provided') . '</p>
          <p><strong>Gift coin balance:</strong> ' . number_format((int)$m['coins']) . '</p>
          <form method="post" class="card" style="margin-top:12px">
            <input type="hidden" name="csrf" value="' . e(csrf()) . '">
            <input type="hidden" name="action" value="admin_add_coins">
            <input type="hidden" name="member_id" value="' . (int)$m['id'] . '">
            <label>Add gift coins</label>
            <input type="number" name="coins" min="1" max="1000000" step="1" placeholder="Number of coins" required>
            <label>Reason (recorded in admin history)</label>
            <input name="reason" maxlength="255" placeholder="e.g. Welcome bonus or promotion" required>
            <button type="submit">Add coins to this member</button>
          </form>
          <p><strong>Membership:</strong> ' . e($plan) . ($m['membership_ends'] ? ' · Until ' . e($m['membership_ends']) : '') . '</p>
        </div>';
    }

    $audit = $pdo->query("SELECT a.coins_added,a.reason,a.created_at,admin.name AS admin_name,member.name AS member_name,member.id AS member_id FROM admin_coin_adjustments a JOIN users admin ON admin.id=a.admin_user_id JOIN users member ON member.id=a.member_user_id ORDER BY a.id DESC LIMIT 30")->fetchAll();
    echo '<h2>Recent administrator coin credits</h2>';
    if (!$audit) echo '<p class="muted">No administrator coin credits recorded yet.</p>';
    else {
        echo '<div class="card" style="overflow-x:auto"><table><thead><tr><th>Member</th><th>Coins added</th><th>Reason</th><th>Admin</th><th>Date</th></tr></thead><tbody>';
        foreach ($audit as $entry) echo '<tr><td>' . e($entry['member_name']) . ' (#' . (int)$entry['member_id'] . ')</td><td>' . number_format((int)$entry['coins_added']) . '</td><td>' . e($entry['reason']) . '</td><td>' . e($entry['admin_name']) . '</td><td>' . e($entry['created_at']) . '</td></tr>';
        echo '</tbody></table></div>';
    }

    echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin:20px 0">';
    if ($pageNo > 1) echo '<a class="btn btn2" href="?page=admin&p=' . ($pageNo-1) . '&q=' . rawurlencode($search) . '">Previous</a>';
    if ($pageNo < $totalPages) echo '<a class="btn" href="?page=admin&p=' . ($pageNo+1) . '&q=' . rawurlencode($search) . '">Next</a>';
    echo '</div>';
}

/*
| UNKNOWN PAGE
*/

else {

    echo '<h1>Page not found</h1>';
}

layout_end();
?>
