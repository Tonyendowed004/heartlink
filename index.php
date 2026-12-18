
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

function flash(string $msg): void {
    $_SESSION['flash'] = $msg;
}

function go(string $url = '?'): never {
    header("Location: {$url}");
    exit;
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

    $key = getenv('OPENAI_API_KEY');

    if (!$key) {
        return 'AI chat is not configured yet. The administrator must add OPENAI_API_KEY before AI conversations can start.';
    }

    $model = getenv('OPENAI_MODEL') ?: 'gpt-4.1-mini';

    $sys = "You are {$ai['display_name']}, a clearly disclosed AI dating companion on HeartLink. Never claim to be a human or imply you are a real member. Your profile is labelled AI. Be warm, playful, respectful, age-appropriate, and conversational. Do not pressure users for money, intimate images, contact details, or off-platform communication. Do not provide medical, legal, or financial advice. Personality description: {$ai['bio']}. Interests: {$ai['interests']}. Keep replies concise and ask natural follow-up questions.";

    $body = [
        'model' => $model,
        'input' => [
            [
                'role' => 'system',
                'content' => [
                    ['type' => 'input_text', 'text' => $sys]
                ]
            ],
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'input_text', 'text' => $message]
                ]
            ]
        ],
        'max_output_tokens' => 220
    ];

    $ch = curl_init('https://api.openai.com/v1/responses');

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $key
        ],
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_TIMEOUT => 35
    ]);

    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $status < 200 || $status >= 300) {
        throw new RuntimeException(
            'AI provider error. Check API configuration and try again.'
        );
    }

    $data = json_decode($raw, true);
    $out = '';

    foreach (($data['output'] ?? []) as $item) {
        foreach (($item['content'] ?? []) as $part) {
            if (($part['type'] ?? '') === 'output_text') {
                $out .= $part['text'];
            }
        }
    }

    if ($out === '') {
        throw new RuntimeException(
            'The AI service returned an empty response.'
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

/*
|--------------------------------------------------------------------------
| FORM ACTIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    check_csrf();

    $action = $_POST['action'] ?? '';

    try {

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

            $_SESSION['user'] = [
                'id' => (int)$u['id'],
                'name' => $u['name'],
                'role' => $u['role']
            ];

            go('?page=discover');
        }

        /*
        | LOGOUT
        */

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
| LOGIN
*/

elseif ($page === 'login') {

    echo '
<div class="card" style="max-width:480px;margin:auto">

<h1>Welcome back</h1>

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

<div class="card">';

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

    echo '
<div class="card">

<h1>Wallet</h1>

<p>
Gift coins:
<strong class="gold">' .
(int)($w['coins'] ?? 0) .
'</strong>
</p>

<p class="muted">
Payment checkout is not enabled in this starter.
Configure a verified Paystack integration before accepting money or issuing coins.
</p>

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
| UNKNOWN PAGE
*/

else {

    echo '<h1>Page not found</h1>';
}

layout_end();
?>
