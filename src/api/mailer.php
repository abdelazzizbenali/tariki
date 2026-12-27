<?php
// Gmail SMTP helper. Credentials live outside the public web root.
use PHPMailer\PHPMailer\PHPMailer;

function send_tariqi_email(string $to, string $recipientName, string $subject, string $html): bool
{
    $projectRoot = dirname(__DIR__, 2);
    $autoload = $projectRoot . '/vendor/autoload.php';
    if (!is_file($autoload)) return false;

    $configFile = getenv('TARIQI_MAIL_CONFIG') ?: $projectRoot . '/config/mail.php';

    try {
        $config = [];
        if (is_file($configFile)) {
            $config = require $configFile;
            if (!is_array($config)) $config = [];
        }

        // Render can supply the existing Gmail settings as environment secrets,
        // so a config/mail.php file is not required in a deployed container.
        $smtpUser = getenv('TARIQI_SMTP_USER');
        if ($smtpUser !== false && $smtpUser !== '') {
            $config['smtp_user'] = $smtpUser;
        }
        $smtpPassword = getenv('TARIQI_SMTP_APP_PASSWORD');
        if ($smtpPassword !== false && $smtpPassword !== '') {
            $config['smtp_app_password'] = $smtpPassword;
        }
        $fromName = getenv('TARIQI_MAIL_FROM_NAME');
        if ($fromName !== false && $fromName !== '') {
            $config['from_name'] = $fromName;
        }

        if (empty($config['smtp_user']) || empty($config['smtp_app_password'])) return false;

        require_once $autoload;
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = $config['smtp_user'];
        $mail->Password = $config['smtp_app_password'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->setFrom($config['smtp_user'], $config['from_name'] ?? 'طريقي');
        $mail->addAddress($to, $recipientName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->AltBody = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $html)));
        return $mail->send();
    } catch (Throwable $e) {
        error_log('Tariqi mail failed: ' . $e->getMessage());
        return false;
    }
}
