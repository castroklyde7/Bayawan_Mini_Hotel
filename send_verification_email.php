<?php
require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function sendVerificationEmail($to, $name, $code) {
    $mail = new PHPMailer(true);

    // ←←← THESE TWO LINES ARE THE MOST IMPORTANT RIGHT NOW
    $mail->SMTPDebug = 2;                    // Show everything in browser
    $mail->Debugoutput = 'html';             // Make it readable
    // ←←←

    try {
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = 'minihotelcebu@gmail.com';           // your gmail
        $mail->Password   = 'cgci qxul vikf diyq';           // ← MUST BE 16-CHAR APP PASSWORD!
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($to, $name);

        $mail->isHTML(true);
        $mail->Subject = 'Your Verification Code';
        $mail->Body    = "<h2>Hello {$name},</h2>
                          <p>Your verification code is:</p>
                          <h1 style='letter-spacing:8px; font-size:42px;'><b>{$code}</b></h1>
                          <p>This code expires in 15 minutes.</p>
                          <hr><small>" . APP_URL . "</small>";

        $mail->send();
        echo "<h3 style='color:green;'>EMAIL SENT SUCCESSFULLY!</h3>";  // temporary
        return true;

    } catch (Exception $e) {
        // THIS WILL NOW SHOW THE REAL PROBLEM
        echo "<div style='background:#ffcccc;padding:20px;border:2px solid red;font-family:monospace;'>";
        echo "<h3>EMAIL FAILED!</h3>";
        echo "<strong>Error:</strong> " . $mail->ErrorInfo . "<br><br>";
        echo "<strong>Detailed message:</strong> " . $e->getMessage();
        echo "</div>";
        return false;
    }
}