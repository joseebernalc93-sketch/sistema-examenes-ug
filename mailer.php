<?php
// mailer.php — Cliente SMTP TLS puro en PHP + plantilla institucional UG para recuperación de contraseña

if (!function_exists('obtenerEnvCorreo')) {
    function obtenerEnvCorreo($key, $default = '') {
        if (function_exists('get_db_env')) {
            $v = get_db_env($key, null);
            if ($v !== null && $v !== '') {
                return $v;
            }
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') return $_ENV[$key];
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') return $_SERVER[$key];
        $val = getenv($key);
        if ($val !== false && $val !== '') return $val;
        if (isset($GLOBALS[$key]) && $GLOBALS[$key] !== '') return $GLOBALS[$key];
        return $default;
    }
}

if (!function_exists('smtpLeerRespuesta')) {
    function smtpLeerRespuesta($fp) {
        $respuesta = '';
        $codigo = 0;
        while (($linea = fgets($fp, 1024)) !== false) {
            $respuesta .= $linea;
            if (preg_match('/^(\d{3})([\s-])/', $linea, $m)) {
                $codigo = (int)$m[1];
                if ($m[2] === ' ') {
                    break;
                }
            } else {
                break;
            }
        }
        return [$codigo, trim($respuesta)];
    }
}

if (!function_exists('smtpComando')) {
    function smtpComando($fp, $comando, array $codigosEsperados) {
        if ($comando !== null) {
            fwrite($fp, $comando . "\r\n");
        }
        list($codigo, $texto) = smtpLeerRespuesta($fp);
        if (!in_array($codigo, $codigosEsperados, true)) {
            throw new RuntimeException("Error SMTP (código {$codigo}): {$texto}");
        }
        return [$codigo, $texto];
    }
}

if (!function_exists('codificarHeaderUtf8')) {
    function codificarHeaderUtf8($texto) {
        $limpio = str_replace(["\r", "\n"], ' ', (string)$texto);
        return '=?UTF-8?B?' . base64_encode($limpio) . '?=';
    }
}

if (!function_exists('enviarCorreoSmtp')) {
    /**
     * Envía un correo MIME multipart (texto + HTML + imagen inline CID opcional) vía SMTP TLS/SSL.
     * Retorna ['ok' => bool, 'error' => string]
     */
    function enviarCorreoSmtp($destinatarioEmail, $destinatarioNombre, $asunto, $htmlBody, $textBody, $logoInlinePath = null) {
        $host = trim(obtenerEnvCorreo('SMTP_HOST', 'smtp.gmail.com'));
        $port = (int)obtenerEnvCorreo('SMTP_PORT', '587');
        $user = trim(obtenerEnvCorreo('SMTP_USER', ''));
        $pass = obtenerEnvCorreo('SMTP_PASS', '');
        $fromEmail = trim(obtenerEnvCorreo('SMTP_FROM_EMAIL', $user));
        $fromName = trim(obtenerEnvCorreo('SMTP_FROM_NAME', 'Sistema de Exámenes UG'));
        $secure = strtolower(trim(obtenerEnvCorreo('SMTP_SECURE', $port === 465 ? 'ssl' : 'tls')));

        // Gmail App Passwords suelen copiarse con espacios (ej: "abcd efgh ijkl mnop")
        if (stripos($host, 'gmail.com') !== false) {
            $pass = preg_replace('/\s+/', '', $pass);
        }

        if ($user === '' || $pass === '' || $fromEmail === '') {
            return [
                'ok' => false,
                'error' => 'El servicio de correo SMTP aún no está configurado en el servidor (faltan variables SMTP_USER y SMTP_PASS).'
            ];
        }

        if (!filter_var($destinatarioEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'ok' => false,
                'error' => 'La dirección de correo vinculada no tiene un formato válido.'
            ];
        }

        $hasInlineLogo = ($logoInlinePath && file_exists($logoInlinePath) && is_readable($logoInlinePath));
        $boundaryRel = '=_UG_Rel_' . bin2hex(random_bytes(12));
        $boundaryAlt = '=_UG_Alt_' . bin2hex(random_bytes(12));

        $toSafeName = str_replace(["\r", "\n", '<', '>'], '', (string)$destinatarioNombre);
        $fromHeader = codificarHeaderUtf8($fromName) . " <{$fromEmail}>";
        $toHeader = $toSafeName !== '' ? (codificarHeaderUtf8($toSafeName) . " <{$destinatarioEmail}>") : "<{$destinatarioEmail}>";
        $subjectHeader = codificarHeaderUtf8($asunto);
        $messageIdDomain = preg_replace('/[^a-zA-Z0-9\.\-]/', '', parse_url(obtenerEnvCorreo('APP_URL', 'https://sistema-examenes-ug.vercel.app'), PHP_URL_HOST) ?: 'sistema-examenes-ug.vercel.app');
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $messageIdDomain . '>';

        $headers = [
            "Date: " . date('r'),
            "Message-ID: {$messageId}",
            "From: {$fromHeader}",
            "To: {$toHeader}",
            "Subject: {$subjectHeader}",
            "MIME-Version: 1.0",
            "Auto-Submitted: auto-generated",
            "X-Mailer: SistemaExamenesUG-Mailer/1.0"
        ];

        $altPart = "--{$boundaryAlt}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($textBody)) . "\r\n"
            . "--{$boundaryAlt}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody)) . "\r\n"
            . "--{$boundaryAlt}--\r\n";

        if ($hasInlineLogo) {
            $headers[] = "Content-Type: multipart/related; boundary=\"{$boundaryRel}\"";
            $logoBytes = file_get_contents($logoInlinePath);
            $body = "--{$boundaryRel}\r\n"
                . "Content-Type: multipart/alternative; boundary=\"{$boundaryAlt}\"\r\n\r\n"
                . $altPart . "\r\n"
                . "--{$boundaryRel}\r\n"
                . "Content-Type: image/png; name=\"logo-ug.png\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . "Content-ID: <logo_ug>\r\n"
                . "Content-Disposition: inline; filename=\"logo-ug.png\"\r\n\r\n"
                . chunk_split(base64_encode($logoBytes)) . "\r\n"
                . "--{$boundaryRel}--\r\n";
        } else {
            $headers[] = "Content-Type: multipart/alternative; boundary=\"{$boundaryAlt}\"";
            $body = $altPart;
        }

        $mensajeCompleto = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        // Dot-stuffing RFC 5321
        $mensajeCompleto = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $mensajeCompleto));
        $mensajeCompleto = str_replace("\n", "\r\n", $mensajeCompleto);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $host,
            ]
        ]);

        $scheme = ($secure === 'ssl') ? 'ssl' : 'tcp';
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client("{$scheme}://{$host}:{$port}", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);

        if (!$fp) {
            error_log("SMTP CONNECT ERROR ({$host}:{$port}): [{$errno}] {$errstr}");
            return [
                'ok' => false,
                'error' => 'No se pudo conectar con el servidor de correo. Intenta nuevamente en unos segundos.'
            ];
        }

        stream_set_timeout($fp, 15);

        try {
            smtpComando($fp, null, [220]);
            smtpComando($fp, "EHLO {$messageIdDomain}", [250]);

            if ($secure !== 'ssl') {
                smtpComando($fp, "STARTTLS", [220]);
                $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                    $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                }
                if (!@stream_socket_enable_crypto($fp, true, $cryptoMethod)) {
                    throw new RuntimeException('No se pudo negociar cifrado TLS con el servidor SMTP.');
                }
                smtpComando($fp, "EHLO {$messageIdDomain}", [250]);
            }

            smtpComando($fp, "AUTH LOGIN", [334]);
            smtpComando($fp, base64_encode($user), [334]);
            smtpComando($fp, base64_encode($pass), [235]);

            smtpComando($fp, "MAIL FROM:<{$fromEmail}>", [250]);
            smtpComando($fp, "RCPT TO:<{$destinatarioEmail}>", [250, 251]);
            smtpComando($fp, "DATA", [354]);

            fwrite($fp, $mensajeCompleto . "\r\n.\r\n");
            smtpComando($fp, null, [250]);

            @fwrite($fp, "QUIT\r\n");
            fclose($fp);

            return ['ok' => true, 'error' => ''];
        } catch (Throwable $e) {
            @fclose($fp);
            error_log('SMTP SEND ERROR: ' . $e->getMessage());
            return [
                'ok' => false,
                'error' => 'Error al enviar el correo de recuperación. Verifica la configuración SMTP del servidor.'
            ];
        }
    }
}

if (!function_exists('enviarCorreoRecuperacionUG')) {
    /**
     * Construye y envía el correo institucional UG con enlace de recuperación (vigencia 10 minutos).
     */
    function enviarCorreoRecuperacionUG($emailDestino, $nombreUsuario, $cedula, $resetUrl, $minutosVigencia = 10) {
        $logoPath = __DIR__ . '/apple-touch-icon.png';
        $usaCid = (file_exists($logoPath) && is_readable($logoPath));
        $logoSrc = $usaCid ? 'cid:logo_ug' : 'https://sistema-examenes-ug.vercel.app/apple-touch-icon.png';

        $tzEc = new DateTimeZone('America/Guayaquil');
        $expiraDt = new DateTime('now', $tzEc);
        $expiraDt->modify('+' . (int)$minutosVigencia . ' minutes');
        $horaExpiracion = $expiraDt->format('H:i');
        $fechaExpiracion = $expiraDt->format('d/m/Y');

        $nombreEsc = htmlspecialchars($nombreUsuario, ENT_QUOTES, 'UTF-8');
        $cedulaEsc = htmlspecialchars($cedula, ENT_QUOTES, 'UTF-8');
        $urlEsc = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

        $asunto = 'Restablecer contraseña — Sistema de Exámenes UG';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Restablecer contraseña — Universidad de Guayaquil</title>
</head>
<body style="margin:0; padding:0; background-color:#f1f5f9; font-family:'Segoe UI', Arial, Helvetica, sans-serif; color:#1e293b;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f1f5f9; padding:28px 14px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:560px; background-color:#ffffff; border-radius:16px; overflow:hidden; border:1px solid #e2e8f0; box-shadow:0 8px 24px rgba(15,23,42,0.08);">
          <!-- Franja superior institucional -->
          <tr>
            <td style="background:linear-gradient(135deg, #003366 0%, #004aad 100%); background-color:#003366; padding:10px 24px; text-align:center;">
              <span style="font-size:11px; letter-spacing:1.4px; text-transform:uppercase; color:#dbeafe; font-weight:600;">
                Universidad de Guayaquil &bull; Plataforma Académica
              </span>
            </td>
          </tr>

          <!-- Cabecera con Logo UG -->
          <tr>
            <td align="center" style="padding:28px 32px 16px 32px; background-color:#ffffff;">
              <img src="{$logoSrc}" alt="Logo Universidad de Guayaquil" width="108" style="display:block; width:108px; max-width:108px; height:auto; margin:0 auto 14px auto; border:0;">
              <h1 style="margin:0; font-size:21px; line-height:1.3; color:#003366; font-weight:700;">
                Recuperación de Contraseña
              </h1>
              <p style="margin:6px 0 0 0; font-size:13px; color:#64748b;">
                Sistema de Exámenes &mdash; Facultad de Ciencias Matemáticas y Físicas
              </p>
            </td>
          </tr>

          <!-- Divisor sutil -->
          <tr>
            <td style="padding:0 32px;">
              <div style="height:1px; background-color:#e2e8f0;"></div>
            </td>
          </tr>

          <!-- Cuerpo principal -->
          <tr>
            <td style="padding:24px 32px 20px 32px; font-size:15px; line-height:1.6; color:#334155;">
              <p style="margin:0 0 14px 0;">
                Hola, <strong style="color:#0f172a;">{$nombreEsc}</strong>:
              </p>
              <p style="margin:0 0 18px 0;">
                Recibimos una solicitud para restablecer la contraseña de tu cuenta en el <strong>Sistema de Exámenes UG</strong> asociada a la cédula <strong style="color:#003366;">{$cedulaEsc}</strong>.
              </p>
              <p style="margin:0 0 22px 0;">
                Haz clic en el siguiente botón para crear una nueva contraseña segura:
              </p>

              <!-- Botón CTA -->
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 22px 0;">
                <tr>
                  <td align="center">
                    <a href="{$urlEsc}" target="_blank" style="display:inline-block; background-color:#004aad; color:#ffffff; text-decoration:none; font-size:15px; font-weight:700; padding:14px 30px; border-radius:10px; box-shadow:0 4px 12px rgba(0,74,173,0.28);">
                      Restablecer Contraseña
                    </a>
                  </td>
                </tr>
              </table>

              <!-- Aviso de caducidad y un solo uso -->
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#fffbeb; border:1px solid #fde68a; border-left:4px solid #d97706; border-radius:8px; margin:0 0 20px 0;">
                <tr>
                  <td style="padding:14px 16px; font-size:13px; line-height:1.55; color:#92400e;">
                    <strong style="display:block; margin-bottom:4px; color:#78350f;">Importante sobre la seguridad de este enlace:</strong>
                    &bull; Este enlace caduca en <strong>{$minutosVigencia} minutos</strong> (válido hasta las <strong>{$horaExpiracion}</strong> del {$fechaExpiracion}, hora de Ecuador).<br>
                    &bull; Es de <strong>un solo uso</strong>: una vez que cambies tu contraseña, quedará desactivado automáticamente.<br>
                    &bull; Si no solicitaste este cambio, ignora este correo; tu cuenta permanecerá segura.
                  </td>
                </tr>
              </table>

              <!-- Enlace alternativo -->
              <p style="margin:0 0 8px 0; font-size:12px; color:#64748b;">
                Si el botón no funciona, copia y pega el siguiente enlace en tu navegador:
              </p>
              <div style="background-color:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; font-size:12px; word-break:break-all; color:#004aad;">
                <a href="{$urlEsc}" target="_blank" style="color:#004aad; text-decoration:underline;">{$urlEsc}</a>
              </div>
            </td>
          </tr>

          <!-- Pie institucional -->
          <tr>
            <td style="background-color:#f8fafc; border-top:1px solid #e2e8f0; padding:16px 32px; text-align:center; font-size:12px; color:#64748b; line-height:1.5;">
              <strong style="color:#003366;">Universidad de Guayaquil</strong> &mdash; Sistema de Exámenes Académicos<br>
              Este es un mensaje automático de seguridad. Por favor, no respondas a este correo.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

        $text = "UNIVERSIDAD DE GUAYAQUIL - SISTEMA DE EXAMENES\n"
            . "Recuperacion de Contrasena\n"
            . "==============================================\n\n"
            . "Hola, {$nombreUsuario}:\n\n"
            . "Recibimos una solicitud para restablecer la contrasena de tu cuenta (Cedula: {$cedula}).\n\n"
            . "Abre el siguiente enlace para crear una nueva contrasena:\n"
            . "{$resetUrl}\n\n"
            . "IMPORTANTE:\n"
            . "- Este enlace caduca en {$minutosVigencia} minutos (hasta las {$horaExpiracion} del {$fechaExpiracion}, hora de Ecuador).\n"
            . "- Es de un solo uso y dejara de funcionar inmediatamente despues de cambiar la contrasena.\n"
            . "- Si no realizaste esta solicitud, ignora este mensaje.\n";

        return enviarCorreoSmtp(
            $emailDestino,
            $nombreUsuario,
            $asunto,
            $html,
            $text,
            $usaCid ? $logoPath : null
        );
    }
}
