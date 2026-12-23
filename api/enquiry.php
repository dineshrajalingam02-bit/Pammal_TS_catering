<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

// Never accept cross-site submissions. The session token also protects browsers
// that don't send Fetch Metadata headers. No cross-origin access is enabled.
if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
    respond(403, ['ok' => false]);
}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    respond(405, ['ok' => false]);
}
session_name('kkv_enquiry');
session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
    'path' => '/',
]);
if (!session_start()) {
    respond(503, ['ok' => false]);
}
$_SESSION['enquiry_token'] ??= bin2hex(random_bytes(32));
if ($method === 'GET') {
    respond(200, ['token' => $_SESSION['enquiry_token']]);
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    respond(415, ['ok' => false]);
}
$raw = file_get_contents('php://input', false, null, 0, 16385);
if ($raw === false || strlen($raw) > 16384) {
    respond(413, ['ok' => false]);
}
try {
    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
} catch (JsonException $error) {
    respond(400, ['ok' => false]);
}
if (!is_array($input) || !is_string($input['token'] ?? null) || !hash_equals($_SESSION['enquiry_token'], $input['token'])) {
    respond(403, ['ok' => false]);
}
if (!is_string($input['requestId'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $input['requestId'])) {
    respond(400, ['ok' => false]);
}
$requestId = $input['requestId'];
if (isset($_SESSION['sent_enquiries'][$requestId])) {
    $_SESSION['enquiry_success'] = time();
    respond(200, ['ok' => true]);
}
if (!is_string($input['website'] ?? '') || ($input['website'] ?? '') !== '') {
    respond(422, ['ok' => false]);
}

$limits = ['name' => 120, 'phone' => 20, 'email' => 254, 'event' => 80, 'date' => 10, 'guests' => 6, 'message' => 4000, 'intent' => 30];
$values = [];
$errors = [];
foreach ($limits as $key => $limit) {
    $value = $input[$key] ?? '';
    if (!is_string($value) || !preg_match('//u', $value) || strlen($value) > $limit * 4 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
        $errors[$key] = 'Please enter a valid value.';
        $values[$key] = '';
        continue;
    }
    $values[$key] = trim($value);
    if (preg_match_all('/./us', $value) > $limit || ($key !== 'message' && preg_match('/[\r\n]/', $value))) {
        $errors[$key] = 'Please enter a valid value.';
    }
}
if ($values['name'] === '') $errors['name'] = 'Please enter your full name.';
if (!preg_match('/^\+?[\d ()-]{7,20}$/D', $values['phone']) || strlen(preg_replace('/\D/', '', $values['phone'])) < 7) $errors['phone'] = 'Please enter a valid phone number.';
if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Please enter a valid email address.';
if (!in_array($values['event'], ['Weddings', 'Receptions', 'Engagements', 'Family celebrations', 'Corporate functions and seminars', 'Cultural events', 'Others'], true)) $errors['event'] = 'Please choose an event type.';
if (!in_array($values['intent'], ['Event enquiry', 'Venue visit'], true)) $errors['intent'] = 'Please choose an enquiry type.';
if ($values['guests'] !== '' && (!ctype_digit($values['guests']) || (int)$values['guests'] < 1 || (int)$values['guests'] > 100000)) $errors['guests'] = 'Please enter a guest count between 1 and 100,000.';
if ($values['date'] !== '') {
    $zone = new DateTimeZone('Asia/Kolkata');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $values['date'], $zone);
    if (!$date || $date->format('Y-m-d') !== $values['date'] || $date < new DateTimeImmutable('today', $zone)) $errors['date'] = 'Please choose today or a future date.';
}
if ($errors) respond(422, ['ok' => false, 'errors' => $errors]);

// Defaults to a private file alongside public_html, never inside the build.
// XAMPP's default private location is C:/xampp/kkv-mail-config.php.
$documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
$configPath = getenv('KKV_MAIL_CONFIG') ?: ($documentRoot ? dirname($documentRoot) . '/kkv-mail-config.php' : '');
try {
    $config = is_file($configPath) ? require $configPath : [];
    if (!is_array($config)) throw new RuntimeException('Mail config must be an array.');
    foreach (['owner_email', 'smtp_host', 'smtp_username', 'smtp_password', 'from_email'] as $key) {
        if (!is_string($config[$key] ?? null) || trim($config[$key]) === '') throw new RuntimeException('Mail not configured.');
    }
    if (!filter_var($config['owner_email'], FILTER_VALIDATE_EMAIL) || !filter_var($config['from_email'], FILTER_VALIDATE_EMAIL) || !in_array($config['smtp_encryption'] ?? '', ['ssl', 'tls'], true) || !is_int($config['smtp_port'] ?? null) || $config['smtp_port'] < 1 || $config['smtp_port'] > 65535) {
        throw new RuntimeException('Invalid mail configuration.');
    }
} catch (Throwable $error) {
    // Do not disclose mailbox addresses, passwords, or provider errors.
    error_log('KKV enquiry: mail configuration unavailable.');
    respond(503, ['ok' => false]);
}

// Persist rate limits across PHP sessions. Store only hashed IPs and timestamps,
// outside the website; do not trust client-supplied forwarding headers.
$rateDir = sys_get_temp_dir() . '/kkv-enquiry-' . substr(hash('sha256', __DIR__), 0, 16);
if (!is_dir($rateDir) && !mkdir($rateDir, 0700, true) && !is_dir($rateDir)) respond(503, ['ok' => false]);
$rateFile = $rateDir . '/' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown') . '.json';
$rateHandle = fopen($rateFile, 'c+');
if (!$rateHandle || !flock($rateHandle, LOCK_EX)) respond(503, ['ok' => false]);
$now = time();
$attempts = json_decode(stream_get_contents($rateHandle), true) ?: [];
$attempts = array_values(array_filter($attempts, static fn($time) => is_int($time) && $time > $now - 3600));
$recent = array_filter($attempts, static fn($time) => $time > $now - 60);
if (count($attempts) >= 10 || count($recent) >= 3) {
    flock($rateHandle, LOCK_UN);
    fclose($rateHandle);
    header('Retry-After: 60');
    respond(429, ['ok' => false]);
}
$attempts[] = $now;
rewind($rateHandle);
ftruncate($rateHandle, 0);
$saved = fwrite($rateHandle, json_encode($attempts)) !== false && fflush($rateHandle);
flock($rateHandle, LOCK_UN);
fclose($rateHandle);
if (!$saved) respond(503, ['ok' => false]);
// Remove expired rate records occasionally, with a bounded amount of work.
if (random_int(1, 50) === 1) {
    $scanned = 0;
    foreach (new DirectoryIterator($rateDir) as $record) {
        if (++$scanned > 100) break;
        if ($record->isFile() && $record->getMTime() < $now - 86400) @unlink($record->getPathname());
    }
}

try {
    require_once __DIR__ . '/lib/PHPMailer/Exception.php';
    require_once __DIR__ . '/lib/PHPMailer/PHPMailer.php';
    require_once __DIR__ . '/lib/PHPMailer/SMTP.php';
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $config['smtp_host'];
    $mail->Port = $config['smtp_port'];
    $mail->SMTPSecure = $config['smtp_encryption'];
    // Optional private CA bundle for local mail inspection. Verification stays
    // enabled; production hosting normally uses PHP's default trust store.
    if (!empty($config['smtp_ca_file'])) {
        if (!is_string($config['smtp_ca_file']) || !is_readable($config['smtp_ca_file'])) {
            throw new RuntimeException('SMTP CA bundle unavailable.');
        }
        $mail->SMTPOptions = ['ssl' => [
            'cafile' => $config['smtp_ca_file'],
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ]];
    }
    $mail->SMTPAuth = true;
    $mail->Username = $config['smtp_username'];
    $mail->Password = $config['smtp_password'];
    $mail->Timeout = 15;
    $mail->Timelimit = 30;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($config['from_email'], $config['from_name'] ?? 'Pammal TS Catering Website');
    $mail->addAddress($config['owner_email']);
    if ($values['email'] !== '') $mail->addReplyTo($values['email'], $values['name']);
    $mail->Subject = 'New Pammal TS Catering enquiry: ' . $values['event'];
    $mail->Body = "New enquiry from the Pammal TS Catering website\n\n"
        . "Name: {$values['name']}\nPhone: {$values['phone']}\n"
        . 'Email: ' . ($values['email'] ?: 'Not provided') . "\n"
        . "Interested in: {$values['intent']}\nEvent: {$values['event']}\n"
        . 'Preferred date: ' . ($values['date'] ?: 'To be discussed') . "\n"
        . 'Estimated guests: ' . ($values['guests'] ?: 'To be discussed') . "\n\n"
        . 'Message: ' . ($values['message'] ?: 'No additional message') . "\n\n"
        . "This is an enquiry, not a confirmed booking.\n";
    $mail->send();
    $_SESSION['sent_enquiries'][$requestId] = $now;
    $_SESSION['sent_enquiries'] = array_slice($_SESSION['sent_enquiries'], -20, null, true);
    // Success means the SMTP server accepted the email, not guaranteed inbox delivery.
    $_SESSION['enquiry_success'] = time();
    respond(200, ['ok' => true]);
} catch (Throwable $error) {
    error_log('KKV enquiry: SMTP delivery failed.');
    respond(502, ['ok' => false]);
}
