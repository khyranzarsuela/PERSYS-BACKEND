<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * Load environment variables from .env (if present) and merge with system env.
 *
 * @return array<string, string>
 */
function load_persys_env(): array
{
    static $env = null;

    if ($env !== null) {
        return $env;
    }

    $env = [];
    $envPath = __DIR__ . '/.env';

    if (is_file($envPath) && is_readable($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }

                $pos = strpos($trimmed, '=');
                if ($pos === false) {
                    continue;
                }

                $key = trim(substr($trimmed, 0, $pos));
                $val = trim(substr($trimmed, $pos + 1));

                // Strip surrounding single or double quotes if present.
                if (
                    strlen($val) >= 2 &&
                    (($val[0] === '"' && $val[strlen($val) - 1] === '"') ||
                     ($val[0] === "'" && $val[strlen($val) - 1] === "'"))
                ) {
                    $val = substr($val, 1, -1);
                }

                if ($key !== '') {
                    $env[$key] = $val;
                }
            }
        }
    }

    return $env;
}

/**
 * Read a configuration variable from system environment or .env file.
 */
function persys_env(string $key, string $default = ''): string
{
    $sysVal = getenv($key);
    if ($sysVal !== false && trim((string) $sysVal) !== '') {
        return trim((string) $sysVal);
    }

    if (isset($_ENV[$key]) && trim((string) $_ENV[$key]) !== '') {
        return trim((string) $_ENV[$key]);
    }

    $fileEnv = load_persys_env();
    if (isset($fileEnv[$key]) && $fileEnv[$key] !== '') {
        return $fileEnv[$key];
    }

    return $default;
}

/**
 * Send the Service Credits Updated notification email to a single employee.
 * Logs any failure and returns false instead of throwing so batch processing continues.
 */
function send_service_credit_update_email(string $recipientEmail, string $recipientName = ''): bool
{
    $recipientEmail = trim($recipientEmail);

    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        error_log(sprintf(
            'PERSYS Mailer: Skipped invalid or missing email address "%s" for employee "%s".',
            $recipientEmail,
            $recipientName
        ));
        return false;
    }

    $smtpHost = persys_env('SMTP_HOST');
    $smtpPort = (int) persys_env('SMTP_PORT', '587');
    $smtpUsername = persys_env('SMTP_USERNAME');
    $smtpPassword = persys_env('SMTP_PASSWORD');
    $smtpFromName = persys_env(
        'SMTP_FROM_NAME',
        'PERSYS – Personnel Information Management System'
    );

    if ($smtpHost === '' || $smtpPort <= 0 || $smtpUsername === '' || $smtpPassword === '') {
        error_log(sprintf(
            'PERSYS Mailer: SMTP credentials are not configured in .env. Could not send email to "%s".',
            $recipientEmail
        ));
        return false;
    }

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $smtpHost;
        $mail->Port = $smtpPort;
        $mail->SMTPAuth = true;
        $mail->Username = $smtpUsername;
        $mail->Password = $smtpPassword;
        $mail->SMTPSecure = ($smtpPort === 465)
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;

        $mail->setFrom($smtpUsername, $smtpFromName);
        $mail->addAddress($recipientEmail, $recipientName);

        $mail->isHTML(false);
        $mail->Subject = 'Service Credits Updated – PERSYS';
        $mail->Body =
            "Hello!\n" .
            "Good news! Your Service Credits have been successfully updated. Your newly added service credits are now reflected in your account.\n\n" .
            "You can now log in to your PERSYS account and check your updated Service Credits balance.\n\n" .
            "Thank you!\n" .
            "PERSYS – Personnel Information Management System";

        return $mail->send();
    } catch (PHPMailerException $e) {
        error_log(sprintf(
            'PERSYS Mailer PHPMailerException for "%s": %s',
            $recipientEmail,
            $e->getMessage()
        ));
        return false;
    } catch (Throwable $e) {
        error_log(sprintf(
            'PERSYS Mailer Error for "%s": %s',
            $recipientEmail,
            $e->getMessage()
        ));
        return false;
    }
}
