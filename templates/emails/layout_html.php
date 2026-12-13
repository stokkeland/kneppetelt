<?php
/**
 * HTML email wrapper. Emails are not web pages: inline styles are needed here
 * (mail clients ignore stylesheets), and the site's CSP does not apply.
 *
 * @var \Kneppetelt\Core\ViewHelpers $h
 * @var string $content
 * @var string $subject
 * @var string $productName
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h->e($subject) ?></title>
</head>
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;color:#1b1f27;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center">
<table role="presentation" width="560" cellspacing="0" cellpadding="0" style="max-width:560px;width:100%;background:#ffffff;border:1px solid #d9dde5;border-radius:10px;">
<tr><td style="padding:20px 28px;border-bottom:1px solid #d9dde5;font-weight:700;font-size:18px;"><?= $h->e($productName) ?></td></tr>
<tr><td style="padding:28px;font-size:15px;line-height:1.55;">
<?= $content ?>
</td></tr>
</table>
<p style="font-size:12px;color:#5b6474;margin-top:16px;"><?= $h->t('email.footer', ['product' => $productName]) ?></p>
</td></tr></table>
</body>
</html>
