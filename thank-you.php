<?php
declare(strict_types=1);

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
session_name('kkv_enquiry');
session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();
$submittedAt = $_SESSION['enquiry_success'] ?? 0;
if (!is_int($submittedAt) || $submittedAt < time() - 300) {
    header('Location: enquiry', true, 303);
    exit;
}
// Consume the confirmation once so refreshes cannot create extra page conversions.
unset($_SESSION['enquiry_success']);
session_write_close();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#491d29">
    <meta name="robots" content="noindex, nofollow">
    <title>Thank You for Your Enquiry | Pammal TS Catering</title>
    <meta name="description" content="Your enquiry has been sent to the Pammal TS Catering catering team.">
    <link rel="icon" type="image/png" href="./favicon.png">
    <link rel="stylesheet" href="./assets/main-n0D7gtFe.css">
    <script async src="https://www.googletagmanager.com/gtm.js?id=AW-17870180927"></script>
    <script>
    window.dataLayer = window.dataLayer || [];
    function gtag(){dataLayer.push(arguments);}
    gtag('js', new Date());
    </script>
    <style>
        .thank-you-header{padding:24px 6%;border-bottom:1px solid var(--line)}
        .thank-you-brand{font-family:Georgia,serif;font-size:24px;letter-spacing:3px;color:var(--wine)}
        .thank-you-main{min-height:75svh;display:grid;align-content:center;max-width:900px}
        .thank-you-main h1{font-size:clamp(40px,7vw,76px);line-height:1.15;margin-bottom:28px}
        .thank-you-main>p:not(.eyebrow){max-width:580px;line-height:1.8}
        .thank-you-main .button-row{margin-top:28px;gap:16px}
        .thank-you-note{font-size:13px;margin-top:24px}
        @media(max-width:600px){.thank-you-main{padding:64px 24px}.thank-you-main .button{width:100%}}
    </style>
</head>
<body>
    <a href="#main" class="skip-link">Skip to content</a>
    <header class="thank-you-header"><a class="thank-you-brand" href="./" aria-label="Pammal TS Catering home">PAMMAL TS CATERING</a></header>
    <main id="main" class="section thank-you-main">
        <p class="eyebrow">YOUR ENQUIRY HAS BEEN SENT</p>
        <h1>Thank you for<br><em>getting in touch.</em></h1>
        <p>Your enquiry has been sent to the Pammal TS Catering catering team. We’ll contact you to discuss your celebration and arrangements.</p>
        <p class="thank-you-note">Your date and booking are subject to confirmation by the catering team.</p>
        <div class="button-row">
            <a class="button" href="gallery#gallery">View Gallery</a>
            <a class="button secondary" href="./">Back to Home</a>
        </div>
    </main>
</body>
</html>
