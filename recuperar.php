<?php
session_start();
include "db.php";
require_once __DIR__ . "/mailer.php";

// ======================================================
// HELPERS DE SEGURIDAD Y CONFIGURACIÓN
// ======================================================
const RESET_TOKEN_MINUTES = 10;
const RESET_COOLDOWN_MINUTES = 10;
const RESET_MAX_PER_24H = 3;
const RESET_CSRF_SECRET = 'UG_CSRF_RESET_KEY_2026_EXAMENES_SEGURIDAD';

function generarCsrfReset() {
    $ts = (string)time();
    $nonce = bin2hex(random_bytes(16));
    $payload = $ts . '|' . $nonce;
    $sig = hash_hmac('sha256', $payload, RESET_CSRF_SECRET);
    return base64_encode($payload . '|' . $sig);
}

function verificarCsrfReset($token) {
    $decoded = base64_decode((string)$token, true);
    if (!$decoded) return false;
    $parts = explode('|', $decoded);
    if (count($parts) !== 3) return false;
    list($ts, $nonce, $sig) = $parts;
    if (!ctype_digit($ts) || strlen($nonce) !== 32) return false;
    $age = time() - (int)$ts;
    if ($age < -60 || $age > 3600) return false;
    $expected = hash_hmac('sha256', $ts . '|' . $nonce, RESET_CSRF_SECRET);
    return hash_equals($expected, $sig);
}

function firmarEstadoEnvio($tokenId, $usuarioId) {
    $payload = ((int)$tokenId) . '|' . ((int)$usuarioId);
    $sig = hash_hmac('sha256', 'rid|' . $payload, RESET_CSRF_SECRET);
    return rtrim(strtr(base64_encode($payload . '|' . $sig), '+/', '-_'), '=');
}

function verificarEstadoEnvio($rid) {
    $b64 = strtr((string)$rid, '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad > 0) $b64 .= str_repeat('=', 4 - $pad);
    $decoded = base64_decode($b64, true);
    if (!$decoded) return null;
    $parts = explode('|', $decoded);
    if (count($parts) !== 3) return null;
    list($tid, $uid, $sig) = $parts;
    if (!ctype_digit($tid) || !ctype_digit($uid)) return null;
    $expected = hash_hmac('sha256', 'rid|' . $tid . '|' . $uid, RESET_CSRF_SECRET);
    if (!hash_equals($expected, $sig)) return null;
    return ['token_id' => (int)$tid, 'usuario_id' => (int)$uid];
}

function esVerdaderoPg($val) {
    return ($val === true || $val === 1 || $val === '1' || $val === 't' || $val === 'true');
}

function formatearTiempoEspera24h($segundos) {
    $segundos = max(0, (int)$segundos);
    $horas = intdiv($segundos, 3600);
    $mins = intdiv($segundos % 3600, 60);
    if ($horas > 0) {
        return "{$horas} h {$mins} min";
    }
    return max(1, $mins) . " min";
}

function obtenerBaseUrlUG() {
    $envUrl = trim(obtenerEnvCorreo('APP_URL', ''));
    if ($envUrl !== '') {
        return rtrim($envUrl, '/');
    }
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') ||
        (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) ||
        !empty(obtenerEnvCorreo('VERCEL', ''))
    );
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? 'sistema-examenes-ug.vercel.app');
    $host = preg_replace('/[^a-zA-Z0-9\.\-:\[\]]/', '', $host);

    $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '/recuperar.php');
    $scriptDir = str_replace('\\', '/', $scriptDir);
    if ($scriptDir === '/' || $scriptDir === '.' || $scriptDir === '/api') {
        $scriptDir = '';
    }
    return $scheme . '://' . $host . rtrim($scriptDir, '/');
}

function obtenerIpCliente() {
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return substr(trim($parts[0]), 0, 64);
    }
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
}

/**
 * Evalúa la fortaleza de una contraseña según las reglas obligatorias:
 * - Mínimo 12 caracteres
 * - Al menos 1 mayúscula (A-Z)
 * - Al menos 1 minúscula (a-z)
 * - Al menos 1 número (0-9)
 * - Al menos 1 símbolo (carácter no alfanumérico)
 */
function evaluarSeguridadPassword($password) {
    $len = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
    $tieneLongitud = ($len >= 12);
    $tieneMayus = (bool)preg_match('/[A-Z]/', $password);
    $tieneMinus = (bool)preg_match('/[a-z]/', $password);
    $tieneNumero = (bool)preg_match('/[0-9]/', $password);
    $tieneSimbolo = (bool)preg_match('/[^A-Za-z0-9\s]/', $password);

    $cumpleMinimos = ($tieneLongitud && $tieneMayus && $tieneMinus && $tieneNumero && $tieneSimbolo);

    if (!$cumpleMinimos) {
        return [
            'nivel' => 'insegura',
            'permitida' => false,
            'mensaje' => 'La contraseña es insegura. Debe tener mínimo 12 caracteres e incluir mayúsculas, minúsculas, números y símbolos.'
        ];
    }

    preg_match_all('/[0-9]/', $password, $mNum);
    preg_match_all('/[^A-Za-z0-9\s]/', $password, $mSym);
    $sinRepeticionExcesiva = !preg_match('/(.)\1{2,}/', $password);

    $esFuerte = (
        $len >= 16 ||
        ($len >= 14 && (count($mNum[0]) + count($mSym[0])) >= 3 && $sinRepeticionExcesiva)
    );

    return [
        'nivel' => $esFuerte ? 'segura' : 'media',
        'permitida' => true,
        'mensaje' => $esFuerte ? 'Contraseña segura' : 'Seguridad media'
    ];
}

function registrarAuditoriaReset($conn, $usuario, $accion, $detalles) {
    try {
        $stmt = $conn->prepare(
            "INSERT INTO auditoria_log (actor_id, actor_nombre, rol_actor, accion, entidad_afectada, id_afectado, detalles)
             VALUES (?, ?, ?, ?, 'usuarios', ?, ?)"
        );
        if ($stmt) {
            $uid = (int)$usuario['id'];
            $nombre = (string)$usuario['nombres'];
            $rol = (string)($usuario['rol'] ?? 'usuario');
            $stmt->bind_param("isssis", $uid, $nombre, $rol, $accion, $uid, $detalles);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('AUDITORIA RESET ERROR: ' . $e->getMessage());
    }
}

/**
 * Consulta los límites por usuario:
 * - Cooldown de 10 minutos entre solicitudes de envío de correo.
 * - Máximo 3 solicitudes generadas en las últimas 24 horas.
 */
function obtenerEstadoLimitesReset($conn, $usuarioId) {
    $estado = [
        'intentos_24h' => 0,
        'restantes_24h' => RESET_MAX_PER_24H,
        'limite_24h_alcanzado' => false,
        'en_cooldown' => false,
        'segundos_cooldown' => 0,
        'segundos_desbloqueo_24h' => 0,
    ];

    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS intentos_24h,
                MIN(created_at) AS primer_intento_24h,
                MAX(created_at) AS ultimo_intento,
                NOW() AS db_now
         FROM password_reset_tokens
         WHERE usuario_id = ?
           AND created_at > (NOW() - INTERVAL 24 HOUR)"
    );
    if (!$stmt) return $estado;

    $uid = (int)$usuarioId;
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = ($res && $res->num_rows > 0) ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!$row) return $estado;

    $intentos = (int)($row['intentos_24h'] ?? 0);
    $dbNowTs = !empty($row['db_now']) ? strtotime($row['db_now']) : time();

    $estado['intentos_24h'] = $intentos;
    $estado['restantes_24h'] = max(0, RESET_MAX_PER_24H - $intentos);
    $estado['limite_24h_alcanzado'] = ($intentos >= RESET_MAX_PER_24H);

    if (!empty($row['primer_intento_24h'])) {
        $primerTs = strtotime($row['primer_intento_24h']);
        $estado['segundos_desbloqueo_24h'] = max(0, ($primerTs + 86400) - $dbNowTs);
    }

    if (!empty($row['ultimo_intento'])) {
        $ultimoTs = strtotime($row['ultimo_intento']);
        $segCooldown = max(0, ($ultimoTs + (RESET_COOLDOWN_MINUTES * 60)) - $dbNowTs);
        $estado['segundos_cooldown'] = $segCooldown;
        $estado['en_cooldown'] = ($segCooldown > 0);
    }

    return $estado;
}

// Garantizar tabla en desarrollo local MySQL (en Supabase ya existe con RLS)
if (isset($es_supabase) && !$es_supabase) {
    @$conn->query("CREATE TABLE IF NOT EXISTS password_reset_tokens (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        usuario_id INT NOT NULL,
        token_hash VARCHAR(64) NOT NULL UNIQUE,
        email_enviado VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        used_at DATETIME NULL DEFAULT NULL,
        completado TINYINT(1) NOT NULL DEFAULT 0,
        ip_solicitud VARCHAR(64) NULL,
        INDEX idx_prt_usuario_created (usuario_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $chkComp = @$conn->query("SHOW COLUMNS FROM password_reset_tokens LIKE 'completado'");
    if (!$chkComp || $chkComp->num_rows == 0) {
        @$conn->query("ALTER TABLE password_reset_tokens ADD COLUMN completado TINYINT(1) NOT NULL DEFAULT 0");
    }
}

function buscarTokenRecuperacion($conn, $rawToken) {
    if (!is_string($rawToken) || !preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
        return ['estado' => 'invalido', 'row' => null, 'segundos_restantes' => 0];
    }
    $tokenHash = hash('sha256', $rawToken);
    $stmt = $conn->prepare(
        "SELECT t.id AS token_id, t.usuario_id, t.email_enviado, t.used_at, t.completado, t.expires_at,
                CASE WHEN t.expires_at <= NOW() THEN 1 ELSE 0 END AS esta_expirado,
                NOW() AS db_now,
                u.nombres, u.cedula, u.email, u.rol, u.estado
         FROM password_reset_tokens t
         INNER JOIN usuarios u ON u.id = t.usuario_id
         WHERE t.token_hash = ?
         LIMIT 1"
    );
    if (!$stmt) {
        return ['estado' => 'invalido', 'row' => null, 'segundos_restantes' => 0];
    }
    $stmt->bind_param("s", $tokenHash);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = ($res && $res->num_rows === 1) ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!$row) {
        return ['estado' => 'invalido', 'row' => null, 'segundos_restantes' => 0];
    }
    if (!empty($row['used_at'])) {
        $estadoUsado = esVerdaderoPg($row['completado'] ?? false) ? 'completado' : 'usado';
        return ['estado' => $estadoUsado, 'row' => $row, 'segundos_restantes' => 0];
    }
    if ((int)$row['esta_expirado'] === 1) {
        return ['estado' => 'expirado', 'row' => $row, 'segundos_restantes' => 0];
    }
    if (($row['estado'] ?? '') !== 'aceptado') {
        return ['estado' => 'invalido', 'row' => $row, 'segundos_restantes' => 0];
    }

    $segRestantes = max(0, strtotime($row['expires_at']) - strtotime($row['db_now']));
    return ['estado' => 'valido', 'row' => $row, 'segundos_restantes' => $segRestantes];
}

// ======================================================
// CONTROLADOR DE ESTADOS
// ======================================================
$csrfTokenActual = generarCsrfReset();
$paso = 'cedula'; // cedula | confirmar_envio | correo_enviado | restablecer | token_invalido | limite_alcanzado | exito
$error = '';
$usuarioEncontrado = null;
$tokenActual = '';
$tokenMotivoInvalido = '';
$segundosRestantes = 0;
$limitesUsuario = [
    'intentos_24h' => 0,
    'restantes_24h' => RESET_MAX_PER_24H,
    'limite_24h_alcanzado' => false,
    'en_cooldown' => false,
    'segundos_cooldown' => 0,
    'segundos_desbloqueo_24h' => 0,
];

// 1) Vistas GET (PRG seguro: recargar NUNCA reenvía correos)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['exito']) && $_GET['exito'] === '1') {
        $paso = 'exito';
    } elseif (isset($_GET['enviado']) && $_GET['enviado'] === '1' && !empty($_GET['rid'])) {
        $estadoRid = verificarEstadoEnvio($_GET['rid']);
        if ($estadoRid) {
            $stmtR = $conn->prepare(
                "SELECT t.id AS token_id, t.usuario_id, t.email_enviado, t.used_at, t.completado, t.expires_at,
                        CASE WHEN t.expires_at <= NOW() THEN 1 ELSE 0 END AS esta_expirado,
                        NOW() AS db_now,
                        u.nombres, u.cedula, u.email
                 FROM password_reset_tokens t
                 INNER JOIN usuarios u ON u.id = t.usuario_id
                 WHERE t.id = ? AND t.usuario_id = ?
                 LIMIT 1"
            );
            if ($stmtR) {
                $tid = (int)$estadoRid['token_id'];
                $uid = (int)$estadoRid['usuario_id'];
                $stmtR->bind_param("ii", $tid, $uid);
                $stmtR->execute();
                $resR = $stmtR->get_result();
                $rowR = ($resR && $resR->num_rows === 1) ? $resR->fetch_assoc() : null;
                $stmtR->close();

                if ($rowR) {
                    $usuarioEncontrado = $rowR;
                    $limitesUsuario = obtenerEstadoLimitesReset($conn, $uid);

                    if (esVerdaderoPg($rowR['completado'] ?? false)) {
                        // El usuario ya cambió la contraseña y recargó esta pestaña
                        $paso = 'exito';
                    } elseif (empty($rowR['used_at']) && (int)$rowR['esta_expirado'] === 0) {
                        // Sigue vigente el enlace enviado: mostrar estado sin reenviar correo
                        $segundosRestantes = max(0, strtotime($rowR['expires_at']) - strtotime($rowR['db_now']));
                        $paso = 'correo_enviado';
                    } else {
                        // El enlace ya expiró o fue reemplazado
                        if ($limitesUsuario['limite_24h_alcanzado']) {
                            $paso = 'limite_alcanzado';
                        } else {
                            $paso = 'token_invalido';
                            $tokenMotivoInvalido = 'El enlace enviado anteriormente ha caducado (límite de 10 minutos). Puedes solicitar uno nuevo.';
                        }
                    }
                }
            }
        }
    } elseif (isset($_GET['token'])) {
        $tokenActual = trim((string)$_GET['token']);
        $verif = buscarTokenRecuperacion($conn, $tokenActual);

        if ($verif['estado'] === 'valido') {
            $paso = 'restablecer';
            $usuarioEncontrado = $verif['row'];
            $segundosRestantes = $verif['segundos_restantes'];
        } else {
            if (!empty($verif['row']['usuario_id'])) {
                $usuarioEncontrado = $verif['row'];
                $limitesUsuario = obtenerEstadoLimitesReset($conn, (int)$verif['row']['usuario_id']);
            }
            if ($verif['estado'] === 'completado') {
                $paso = 'exito';
            } elseif ($limitesUsuario['limite_24h_alcanzado']) {
                $paso = 'limite_alcanzado';
            } else {
                $paso = 'token_invalido';
                if ($verif['estado'] === 'usado') {
                    $tokenMotivoInvalido = 'Este enlace de recuperación ya fue utilizado o reemplazado y dejó de estar activo por seguridad.';
                } elseif ($verif['estado'] === 'expirado') {
                    $tokenMotivoInvalido = 'Este enlace de recuperación ha caducado (superó el límite de 10 minutos). Por favor solicita uno nuevo.';
                } else {
                    $tokenMotivoInvalido = 'El enlace de recuperación no es válido o ha sido alterado.';
                }
            }
        }
    }
}

// 2) Acciones POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfPost = (string)($_POST['csrf_token'] ?? '');
    if (!verificarCsrfReset($csrfPost)) {
        $error = 'Sesión de formulario expirada. Recarga la página e intenta nuevamente.';
    } elseif (isset($_POST['verificar_cedula'])) {
        // Paso 1: Validar cédula y revisar límites (3 en 24h y cooldown de 10 min)
        $cedula = trim((string)($_POST['cedula'] ?? ''));

        if ($cedula === '') {
            $error = 'Por favor ingresa tu número de cédula.';
        } else {
            $stmt = $conn->prepare("SELECT id, nombres, cedula, email, rol, estado FROM usuarios WHERE cedula = ? LIMIT 1");
            $stmt->bind_param("s", $cedula);
            $stmt->execute();
            $res = $stmt->get_result();

            if ($res && $res->num_rows === 1) {
                $u = $res->fetch_assoc();
                if (($u['estado'] ?? '') !== 'aceptado') {
                    $error = 'Tu cuenta aún no está activa o aceptada. Comunícate con el administrador.';
                } elseif (empty(trim((string)($u['email'] ?? '')))) {
                    $error = 'Esta cuenta no tiene un correo electrónico vinculado. Comunícate con el administrador.';
                } else {
                    $usuarioEncontrado = $u;
                    $limitesUsuario = obtenerEstadoLimitesReset($conn, (int)$u['id']);
                    if ($limitesUsuario['limite_24h_alcanzado']) {
                        $paso = 'limite_alcanzado';
                    } else {
                        $paso = 'confirmar_envio';
                    }
                }
            } else {
                $error = 'No existe ningún usuario registrado con esa cédula.';
            }
            if ($stmt) $stmt->close();
        }
    } elseif (isset($_POST['enviar_enlace'])) {
        // Paso 2: Validar límites (máx 3 en 24h + espera de 10 min), generar token y redirigir (PRG)
        $cedula = trim((string)($_POST['cedula'] ?? ''));
        $stmt = $conn->prepare("SELECT id, nombres, cedula, email, rol, estado FROM usuarios WHERE cedula = ? LIMIT 1");
        $stmt->bind_param("s", $cedula);
        $stmt->execute();
        $res = $stmt->get_result();
        $u = ($res && $res->num_rows === 1) ? $res->fetch_assoc() : null;
        if ($stmt) $stmt->close();

        if (!$u || ($u['estado'] ?? '') !== 'aceptado' || empty(trim((string)($u['email'] ?? '')))) {
            $error = 'No fue posible verificar la cuenta o su correo vinculado.';
            $paso = 'cedula';
        } else {
            $usuarioEncontrado = $u;
            $uid = (int)$u['id'];
            $emailDestino = trim((string)$u['email']);
            $limitesUsuario = obtenerEstadoLimitesReset($conn, $uid);

            if ($limitesUsuario['limite_24h_alcanzado']) {
                $paso = 'limite_alcanzado';
            } elseif ($limitesUsuario['en_cooldown']) {
                $paso = 'confirmar_envio';
                $minsRest = ceil($limitesUsuario['segundos_cooldown'] / 60);
                $error = "Ya generaste un enlace recientemente. Solo puedes solicitar otro correo de recuperación después de 10 minutos (espera aprox. {$minsRest} min).";
            } else {
                // Invalidar tokens anteriores no usados del mismo usuario
                $stmtInv = $conn->prepare("UPDATE password_reset_tokens SET used_at = NOW() WHERE usuario_id = ? AND used_at IS NULL");
                if ($stmtInv) {
                    $stmtInv->bind_param("i", $uid);
                    $stmtInv->execute();
                    $stmtInv->close();
                }

                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $ipCliente = obtenerIpCliente();

                $stmtIns = $conn->prepare(
                    "INSERT INTO password_reset_tokens (usuario_id, token_hash, email_enviado, expires_at, ip_solicitud)
                     VALUES (?, ?, ?, NOW() + INTERVAL 10 MINUTE, ?)"
                );
                $insertOk = false;
                $nuevoTokenId = 0;
                if ($stmtIns) {
                    $stmtIns->bind_param("isss", $uid, $tokenHash, $emailDestino, $ipCliente);
                    $insertOk = $stmtIns->execute();
                    $nuevoTokenId = (int)$stmtIns->insert_id;
                    $stmtIns->close();
                }

                if ($insertOk && $nuevoTokenId <= 0) {
                    $stmtGetId = $conn->prepare("SELECT id FROM password_reset_tokens WHERE token_hash = ? LIMIT 1");
                    if ($stmtGetId) {
                        $stmtGetId->bind_param("s", $tokenHash);
                        $stmtGetId->execute();
                        $resId = $stmtGetId->get_result();
                        if ($resId && $resId->num_rows === 1) {
                            $nuevoTokenId = (int)$resId->fetch_assoc()['id'];
                        }
                        $stmtGetId->close();
                    }
                }

                if (!$insertOk || $nuevoTokenId <= 0) {
                    $paso = 'confirmar_envio';
                    $error = 'No se pudo generar el enlace de recuperación. Intenta nuevamente.';
                } else {
                    $resetUrl = obtenerBaseUrlUG() . '/recuperar.php?token=' . urlencode($rawToken);
                    $envio = enviarCorreoRecuperacionUG(
                        $emailDestino,
                        $u['nombres'],
                        $u['cedula'],
                        $resetUrl,
                        RESET_TOKEN_MINUTES
                    );

                    if ($envio['ok']) {
                        $intentoNum = $limitesUsuario['intentos_24h'] + 1;
                        registrarAuditoriaReset($conn, $u, 'SOLICITUD_RECUPERACION_PASSWORD', "Enlace de recuperación enviado a {$emailDestino} (intento {$intentoNum}/3 en 24h, vigencia 10 min)");

                        // Patrón PRG (Post/Redirect/Get): recargar la página JAMÁS reenvía el correo
                        $rid = firmarEstadoEnvio($nuevoTokenId, $uid);
                        header("Location: recuperar.php?enviado=1&rid=" . urlencode($rid), true, 303);
                        exit;
                    } else {
                        // Si falló SMTP, borrar el registro para no descontar un intento del día ni activar cooldown
                        $stmtDel = $conn->prepare("DELETE FROM password_reset_tokens WHERE id = ?");
                        if ($stmtDel) {
                            $stmtDel->bind_param("i", $nuevoTokenId);
                            $stmtDel->execute();
                            $stmtDel->close();
                        }
                        $paso = 'confirmar_envio';
                        $error = $envio['error'];
                    }
                }
            }
        }
    } elseif (isset($_POST['actualizar_password'])) {
        // Paso 3: Validar token + fortaleza + actualizar y marcar completado = TRUE + PRG
        $tokenActual = trim((string)($_POST['token'] ?? ''));
        $nuevaPassword = (string)($_POST['nueva_password'] ?? '');
        $confirmarPassword = (string)($_POST['confirmar_password'] ?? '');

        $verif = buscarTokenRecuperacion($conn, $tokenActual);
        if ($verif['estado'] !== 'valido') {
            if (!empty($verif['row']['usuario_id'])) {
                $usuarioEncontrado = $verif['row'];
                $limitesUsuario = obtenerEstadoLimitesReset($conn, (int)$verif['row']['usuario_id']);
            }
            if ($verif['estado'] === 'completado') {
                header("Location: recuperar.php?exito=1", true, 303);
                exit;
            } elseif ($limitesUsuario['limite_24h_alcanzado']) {
                $paso = 'limite_alcanzado';
            } else {
                $paso = 'token_invalido';
                if ($verif['estado'] === 'usado') {
                    $tokenMotivoInvalido = 'Este enlace de recuperación ya fue utilizado y fue desactivado.';
                } elseif ($verif['estado'] === 'expirado') {
                    $tokenMotivoInvalido = 'Este enlace de recuperación ha caducado (límite de 10 minutos). Solicita uno nuevo.';
                } else {
                    $tokenMotivoInvalido = 'El enlace de recuperación no es válido.';
                }
            }
        } else {
            $usuarioEncontrado = $verif['row'];
            $segundosRestantes = $verif['segundos_restantes'];
            $eval = evaluarSeguridadPassword($nuevaPassword);

            if (!$eval['permitida']) {
                $paso = 'restablecer';
                $error = $eval['mensaje'];
            } elseif ($nuevaPassword !== $confirmarPassword) {
                $paso = 'restablecer';
                $error = 'Las contraseñas no coinciden. Verifica ambos campos.';
            } else {
                $tokenId = (int)$usuarioEncontrado['token_id'];
                $uid = (int)$usuarioEncontrado['usuario_id'];
                $nuevaPasswordHash = md5($nuevaPassword);

                try {
                    $conn->begin_transaction();

                    // Consumo atómico del token + marca completado = TRUE
                    $stmtUse = $conn->prepare(
                        "UPDATE password_reset_tokens
                         SET used_at = NOW(), completado = TRUE
                         WHERE id = ? AND used_at IS NULL AND expires_at > NOW()"
                    );
                    $stmtUse->bind_param("i", $tokenId);
                    $stmtUse->execute();
                    $consumido = ($stmtUse->affected_rows === 1);
                    $stmtUse->close();

                    if (!$consumido) {
                        $conn->rollback();
                        $limitesUsuario = obtenerEstadoLimitesReset($conn, $uid);
                        if ($limitesUsuario['limite_24h_alcanzado']) {
                            $paso = 'limite_alcanzado';
                        } else {
                            $paso = 'token_invalido';
                            $tokenMotivoInvalido = 'El enlace ya fue utilizado o acaba de caducar. Por favor solicita uno nuevo.';
                        }
                    } else {
                        $stmtUpd = $conn->prepare("UPDATE usuarios SET password = ? WHERE id = ?");
                        $stmtUpd->bind_param("si", $nuevaPasswordHash, $uid);
                        if (!$stmtUpd->execute()) {
                            throw new RuntimeException('Error al actualizar la contraseña.');
                        }
                        $stmtUpd->close();

                        // Invalidar cualquier otro token pendiente del usuario
                        $stmtKillAll = $conn->prepare("UPDATE password_reset_tokens SET used_at = NOW() WHERE usuario_id = ? AND used_at IS NULL");
                        if ($stmtKillAll) {
                            $stmtKillAll->bind_param("i", $uid);
                            $stmtKillAll->execute();
                            $stmtKillAll->close();
                        }

                        $conn->commit();

                        registrarAuditoriaReset($conn, [
                            'id' => $uid,
                            'nombres' => $usuarioEncontrado['nombres'],
                            'rol' => $usuarioEncontrado['rol']
                        ], 'CONTRASENA_RESTABLECIDA', 'Contraseña actualizada mediante enlace seguro por correo (nivel: ' . $eval['nivel'] . ')');

                        // Patrón PRG: recargar muestra "Tu contraseña fue restablecida" limpiamente
                        header("Location: recuperar.php?exito=1", true, 303);
                        exit;
                    }
                } catch (Throwable $e) {
                    try { $conn->rollback(); } catch (Throwable $ignore) {}
                    error_log('RESET PASSWORD TX ERROR: ' . $e->getMessage());
                    $paso = 'restablecer';
                    $error = 'Ocurrió un error al guardar tu nueva contraseña. Intenta nuevamente.';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" href="favicon.ico">
    <link rel="icon" type="image/png" sizes="32x32" href="favicon-32.png">
    <link rel="apple-touch-icon" sizes="180x180" href="apple-touch-icon.png">
    <title>Recuperar Contraseña — Sistema de Exámenes UG</title>
    <style>
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            background: linear-gradient(135deg, #eef4fc 0%, #f8fafc 100%);
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            margin: 0;
            padding: 20px;
            color: #1e293b;
        }
        .container {
            background: #ffffff;
            padding: 36px 34px 30px;
            border-radius: 16px;
            box-shadow: 0 12px 32px rgba(0, 51, 102, 0.10);
            border: 1px solid #e2e8f0;
            width: 100%;
            max-width: 430px;
            text-align: center;
        }
        .logo-ug {
            width: 112px;
            height: auto;
            margin-bottom: 12px;
        }
        h2 {
            margin: 0 0 6px;
            font-size: 20px;
            color: #003366;
            font-weight: 700;
        }
        .subtitle {
            margin: 0 0 20px;
            font-size: 13px;
            color: #64748b;
            line-height: 1.45;
        }
        input[type="text"],
        input[type="password"] {
            width: 100%;
            padding: 12px 14px;
            margin: 8px 0;
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            font-size: 14px;
            color: #0f172a;
            transition: border-color 0.2s, box-shadow 0.2s;
            outline: none;
        }
        input[type="text"]:focus,
        input[type="password"]:focus {
            border-color: #004aad;
            box-shadow: 0 0 0 3px rgba(0, 74, 173, 0.14);
        }
        .btn-primary {
            width: 100%;
            padding: 12px 16px;
            margin-top: 10px;
            background: #004aad;
            color: #ffffff;
            border: none;
            border-radius: 10px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s, opacity 0.2s, transform 0.1s;
            display: inline-block;
            text-decoration: none;
        }
        .btn-primary:hover:not(:disabled) {
            background: #003580;
        }
        .btn-primary:disabled {
            background: #94a3b8;
            cursor: not-allowed;
            opacity: 0.72;
        }
        .btn-secondary {
            display: inline-block;
            width: 100%;
            padding: 10px 14px;
            margin-top: 10px;
            background: #f1f5f9;
            color: #334155;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            transition: background 0.2s;
        }
        .btn-secondary:hover {
            background: #e2e8f0;
            text-decoration: none;
        }
        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-top: 18px;
            color: #004aad;
            text-decoration: none;
            font-size: 14px;
            font-weight: 500;
        }
        .back-link:hover {
            text-decoration: underline;
        }
        .alert {
            padding: 12px 14px;
            border-radius: 10px;
            font-size: 13.5px;
            line-height: 1.5;
            margin: 14px 0 6px;
            text-align: left;
        }
        .alert-error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #b91c1c;
        }
        .alert-success {
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            color: #065f46;
        }
        .alert-warning {
            background: #fffbeb;
            border: 1px solid #fde68a;
            color: #92400e;
        }
        .usuario-info {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            padding: 12px 14px;
            margin-bottom: 14px;
            border-radius: 10px;
            font-size: 13.5px;
            color: #003366;
            text-align: left;
            line-height: 1.5;
        }
        .email-box {
            background: #f8fafc;
            border: 1.5px dashed #93c5fd;
            border-radius: 10px;
            padding: 12px 14px;
            margin: 12px 0 14px;
            font-size: 15px;
            font-weight: 700;
            color: #003366;
            word-break: break-all;
        }
        .quota-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            color: #334155;
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 12px;
        }
        .timer-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #fffbeb;
            border: 1px solid #fcd34d;
            color: #92400e;
            padding: 6px 12px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 600;
            margin-bottom: 14px;
        }
        .timer-pill.expired {
            background: #fef2f2;
            border-color: #fca5a5;
            color: #b91c1c;
        }
        .password-wrapper {
            position: relative;
            width: 100%;
            margin: 8px 0;
        }
        .password-wrapper input {
            margin: 0 !important;
            padding-right: 44px !important;
        }
        .toggle-password {
            position: absolute !important;
            right: 12px !important;
            top: 50% !important;
            transform: translateY(-50%) !important;
            width: 26px !important;
            height: 26px !important;
            background: transparent !important;
            border: none !important;
            padding: 0 !important;
            margin: 0 !important;
            color: #64748b !important;
            cursor: pointer !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            outline: none !important;
            z-index: 5;
        }
        .toggle-password:hover {
            color: #004aad !important;
        }

        /* Medidor de seguridad de contraseña */
        .strength-box {
            margin: 10px 0 12px;
            padding: 12px 14px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            text-align: left;
        }
        .strength-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 12.5px;
            margin-bottom: 7px;
            font-weight: 600;
        }
        .strength-label {
            color: #64748b;
        }
        .strength-badge {
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11.5px;
        }
        .badge-empty { background: #e2e8f0; color: #475569; }
        .badge-red { background: #fee2e2; color: #b91c1c; }
        .badge-yellow { background: #fef3c7; color: #b45309; }
        .badge-green { background: #d1fae5; color: #047857; }

        .strength-track {
            width: 100%;
            height: 9px;
            background: #e2e8f0;
            border-radius: 999px;
            overflow: hidden;
            margin-bottom: 10px;
        }
        .strength-fill {
            height: 100%;
            width: 0%;
            border-radius: 999px;
            transition: width 0.25s ease, background-color 0.25s ease;
        }
        .fill-red { background-color: #dc2626; }
        .fill-yellow { background-color: #f59e0b; }
        .fill-green { background-color: #10b981; }

        .req-list {
            list-style: none;
            padding: 0;
            margin: 0;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 5px 10px;
            font-size: 12px;
        }
        .req-item {
            display: flex;
            align-items: center;
            gap: 6px;
            color: #64748b;
            transition: color 0.2s;
        }
        .req-item.ok {
            color: #059669;
            font-weight: 600;
        }
        .req-item.full-row {
            grid-column: 1 / -1;
        }
        .req-dot {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 15px;
            height: 15px;
            border-radius: 50%;
            font-size: 10px;
            font-weight: 700;
            background: #e2e8f0;
            color: #64748b;
            flex-shrink: 0;
        }
        .req-item.ok .req-dot {
            background: #10b981;
            color: #ffffff;
        }
        .match-hint {
            text-align: left;
            font-size: 12px;
            margin: 4px 0 8px 2px;
            min-height: 17px;
            font-weight: 600;
        }
        .match-ok { color: #059669; }
        .match-bad { color: #dc2626; }
        .status-icon {
            width: 58px;
            height: 58px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 28px;
            margin: 6px auto 12px;
        }
        .icon-success { background: #ecfdf5; color: #059669; border: 2px solid #a7f3d0; }
        .icon-mail { background: #eff6ff; color: #004aad; border: 2px solid #bfdbfe; }
        .icon-error { background: #fef2f2; color: #dc2626; border: 2px solid #fecaca; }
    </style>
</head>
<body>
    <div class="container">
        <img class="logo-ug" src="apple-touch-icon.png" alt="Logo Universidad de Guayaquil" onerror="this.src='https://upload.wikimedia.org/wikipedia/commons/6/6d/LogoUGcolor.png'">
        <h2>Recuperar Contraseña</h2>

        <?php if ($paso === 'cedula'): ?>
            <p class="subtitle">Ingresa tu número de cédula para enviarte un enlace seguro de recuperación a tu correo institucional vinculado.</p>

            <?php if ($error !== ''): ?>
                <div class="alert alert-error">❌ <?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfTokenActual) ?>">
                <input type="text" name="cedula" placeholder="Ingrese su cédula registrada" maxlength="20" required autofocus value="<?= htmlspecialchars((string)($_POST['cedula'] ?? '')) ?>">
                <button type="submit" name="verificar_cedula" class="btn-primary">Verificar Cédula</button>
            </form>

        <?php elseif ($paso === 'confirmar_envio' && $usuarioEncontrado): ?>
            <p class="subtitle">Verifica que el correo institucional vinculado sea el tuyo antes de continuar.</p>

            <div class="quota-pill">
                📊 Solicitudes usadas en 24 h: <?= (int)$limitesUsuario['intentos_24h'] ?> de <?= RESET_MAX_PER_24H ?>
            </div>

            <div class="usuario-info">
                <strong>👤 Usuario:</strong> <?= htmlspecialchars($usuarioEncontrado['nombres']) ?><br>
                <strong>🪪 Cédula:</strong> <?= htmlspecialchars($usuarioEncontrado['cedula']) ?>
            </div>

            <p style="font-size:13.5px; color:#334155; margin:0 0 6px; line-height:1.5;">
                Se enviará un enlace de recuperación al correo vinculado:
            </p>
            <div class="email-box">
                📧 <?= htmlspecialchars($usuarioEncontrado['email']) ?>
            </div>

            <?php if ($limitesUsuario['en_cooldown']): ?>
                <div class="alert alert-warning" style="margin-top:6px;">
                    ⏳ Ya se generó un correo de recuperación recientemente.<br>
                    Solo puedes solicitar otro enlace después de <strong>10 minutos</strong>.
                </div>
                <div class="timer-pill" id="cooldownPill" data-seconds="<?= (int)$limitesUsuario['segundos_cooldown'] ?>">
                    ⏱️ Nuevo envío disponible en: <span id="cooldownText">--:--</span>
                </div>
            <?php else: ?>
                <div class="alert alert-warning" style="margin-top:6px;">
                    ⏱️ El enlace tendrá una caducidad de <strong>10 minutos</strong>, será de <strong>un solo uso</strong> y podrás generar máximo <strong>3 solicitudes en 24 horas</strong>.
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="alert alert-error">❌ <?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfTokenActual) ?>">
                <input type="hidden" name="cedula" value="<?= htmlspecialchars($usuarioEncontrado['cedula']) ?>">
                <button type="submit" name="enviar_enlace" id="btnEnviarEnlace" class="btn-primary" <?= $limitesUsuario['en_cooldown'] ? 'disabled' : '' ?>>
                    Enviar enlace de recuperación
                </button>
            </form>
            <a href="recuperar.php" class="btn-secondary">Usar otra cédula</a>

        <?php elseif ($paso === 'correo_enviado' && $usuarioEncontrado): ?>
            <div class="status-icon icon-mail">✉️</div>
            <p style="font-size:16px; font-weight:700; color:#003366; margin:0 0 8px;">¡Enlace enviado con éxito!</p>

            <div class="quota-pill">
                📊 Solicitud <?= (int)$limitesUsuario['intentos_24h'] ?> de <?= RESET_MAX_PER_24H ?> en 24 horas
            </div>

            <p style="font-size:13.5px; color:#334155; margin:0 0 10px; line-height:1.55;">
                Se envió un enlace de recuperación al correo vinculado:
            </p>
            <div class="email-box">
                📧 <?= htmlspecialchars($usuarioEncontrado['email_enviado'] ?? $usuarioEncontrado['email']) ?>
            </div>

            <div class="timer-pill" id="sentTimerPill" data-seconds="<?= (int)$segundosRestantes ?>" data-limit-reached="<?= $limitesUsuario['limite_24h_alcanzado'] ? '1' : '0' ?>">
                ⏱️ Vigencia del enlace: <span id="sentTimerText">--:--</span>
            </div>

            <div class="alert alert-success" style="margin-top:0;">
                Revisa tu bandeja de entrada (y también <strong>Correo no deseado / Spam</strong>).<br>
                El enlace caduca en <strong>10 minutos</strong> y se desactivará automáticamente al cambiar tu contraseña.
                <?php if ($limitesUsuario['limite_24h_alcanzado']): ?>
                    <br><strong>Nota:</strong> Este fue tu 3.er y último intento disponible en 24 horas.
                <?php else: ?>
                    <br>No podrás generar otro correo hasta que pasen los <strong>10 minutos</strong>.
                <?php endif; ?>
            </div>

            <a href="index.php" class="btn-primary">Ir al inicio de sesión</a>
            <?php if (!$limitesUsuario['limite_24h_alcanzado']): ?>
                <a href="recuperar.php" id="btnReintentarDespues" class="btn-secondary" style="display:none;">Solicitar otro enlace</a>
            <?php endif; ?>

        <?php elseif ($paso === 'limite_alcanzado'): ?>
            <div class="status-icon icon-error">🚫</div>
            <p style="font-size:16px; font-weight:700; color:#b91c1c; margin:0 0 8px;">Límite de solicitudes alcanzado</p>
            <div class="alert alert-error">
                Has alcanzado el límite de generación de solicitudes de recuperación de contraseña (<strong>máximo <?= RESET_MAX_PER_24H ?> intentos en 24 horas</strong>).<br><br>
                Inténtalo de nuevo dentro de <strong>24 horas</strong><?php if (!empty($limitesUsuario['segundos_desbloqueo_24h'])): ?> (disponible nuevamente en aprox. <strong><?= htmlspecialchars(formatearTiempoEspera24h($limitesUsuario['segundos_desbloqueo_24h'])) ?></strong>)<?php endif; ?>.
            </div>
            <a href="index.php" class="btn-primary">Volver al inicio de sesión</a>

        <?php elseif ($paso === 'token_invalido'): ?>
            <div class="status-icon icon-error">⏳</div>
            <p style="font-size:16px; font-weight:700; color:#b91c1c; margin:0 0 8px;">Enlace no disponible</p>
            <div class="alert alert-error">
                <?= htmlspecialchars($tokenMotivoInvalido) ?>
            </div>
            <a href="recuperar.php" class="btn-primary">Solicitar un nuevo enlace</a>

        <?php elseif ($paso === 'restablecer' && $usuarioEncontrado): ?>
            <p class="subtitle">Crea una nueva contraseña segura para tu cuenta.</p>

            <div class="timer-pill" id="timerPill" data-seconds="<?= (int)$segundosRestantes ?>">
                ⏱️ Enlace válido por: <span id="timerText">--:--</span>
            </div>

            <div class="usuario-info">
                <strong>👤 Usuario:</strong> <?= htmlspecialchars($usuarioEncontrado['nombres']) ?><br>
                <strong>📧 Correo:</strong> <?= htmlspecialchars($usuarioEncontrado['email']) ?>
            </div>

            <?php if ($error !== ''): ?>
                <div class="alert alert-error">❌ <?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST" id="formResetPassword" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfTokenActual) ?>">
                <input type="hidden" name="token" value="<?= htmlspecialchars($tokenActual) ?>">

                <div class="password-wrapper">
                    <input type="password" id="nueva_password" name="nueva_password" placeholder="Nueva contraseña (mín. 12 caracteres)" autocomplete="new-password" required>
                    <button type="button" class="toggle-password" onclick="togglePass('nueva_password', this)" title="Mostrar/ocultar contraseña" aria-label="Mostrar/ocultar contraseña">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    </button>
                </div>

                <!-- Barrita de fortaleza en tiempo real -->
                <div class="strength-box">
                    <div class="strength-header">
                        <span class="strength-label">Seguridad de la contraseña</span>
                        <span id="strengthBadge" class="strength-badge badge-empty">Sin evaluar</span>
                    </div>
                    <div class="strength-track">
                        <div id="strengthFill" class="strength-fill"></div>
                    </div>
                    <ul class="req-list">
                        <li id="reqLen" class="req-item full-row"><span class="req-dot">○</span> Mínimo 12 caracteres (<span id="charCount">0</span>/12)</li>
                        <li id="reqUpper" class="req-item"><span class="req-dot">○</span> Mayúscula (A-Z)</li>
                        <li id="reqLower" class="req-item"><span class="req-dot">○</span> Minúscula (a-z)</li>
                        <li id="reqNum" class="req-item"><span class="req-dot">○</span> Número (0-9)</li>
                        <li id="reqSym" class="req-item"><span class="req-dot">○</span> Símbolo (!@#$...)</li>
                    </ul>
                </div>

                <div class="password-wrapper">
                    <input type="password" id="confirmar_password" name="confirmar_password" placeholder="Confirmar nueva contraseña" autocomplete="new-password" required>
                    <button type="button" class="toggle-password" onclick="togglePass('confirmar_password', this)" title="Mostrar/ocultar contraseña" aria-label="Mostrar/ocultar contraseña">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    </button>
                </div>
                <div id="matchHint" class="match-hint"></div>

                <button type="submit" id="btnActualizar" name="actualizar_password" class="btn-primary" disabled>
                    Actualizar Contraseña
                </button>
            </form>

        <?php elseif ($paso === 'exito'): ?>
            <div class="status-icon icon-success">✅</div>
            <p style="font-size:17px; font-weight:700; color:#065f46; margin:0 0 8px;">¡Tu contraseña fue restablecida!</p>
            <div class="alert alert-success">
                Tu contraseña se actualizó correctamente y el enlace de recuperación ha sido desactivado de forma permanente. Ya puedes iniciar sesión con tu nueva clave.
            </div>
            <a href="index.php" class="btn-primary">Iniciar Sesión</a>
        <?php endif; ?>

        <?php if ($paso !== 'exito' && $paso !== 'limite_alcanzado' && $paso !== 'correo_enviado'): ?>
            <a href="index.php" class="back-link">← Volver al inicio de sesión</a>
        <?php endif; ?>
    </div>

    <script>
    function togglePass(inputId, btn) {
        const input = document.getElementById(inputId);
        const svg = btn.querySelector('svg');
        if (!input || !svg) return;
        const isPassword = input.type === 'password';
        input.type = isPassword ? 'text' : 'password';
        if (isPassword) {
            svg.innerHTML = '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line>';
        } else {
            svg.innerHTML = '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle>';
        }
    }

    // Temporizador de cooldown en paso confirmar_envio (10 min entre envíos)
    (function() {
        const pill = document.getElementById('cooldownPill');
        const txt = document.getElementById('cooldownText');
        const btn = document.getElementById('btnEnviarEnlace');
        if (!pill || !txt) return;
        let rem = parseInt(pill.getAttribute('data-seconds') || '0', 10);
        function tick() {
            if (rem <= 0) {
                pill.style.background = '#ecfdf5';
                pill.style.borderColor = '#a7f3d0';
                pill.style.color = '#065f46';
                pill.textContent = '✓ Ya puedes enviar un nuevo enlace';
                if (btn) btn.disabled = false;
                return;
            }
            const m = String(Math.floor(rem / 60)).padStart(2, '0');
            const s = String(rem % 60).padStart(2, '0');
            txt.textContent = m + ':' + s;
            rem--;
            setTimeout(tick, 1000);
        }
        tick();
    })();

    // Temporizador en pantalla de correo enviado (10 min)
    (function() {
        const pill = document.getElementById('sentTimerPill');
        const txt = document.getElementById('sentTimerText');
        const btnRetry = document.getElementById('btnReintentarDespues');
        if (!pill || !txt) return;
        let rem = parseInt(pill.getAttribute('data-seconds') || '0', 10);
        const limitReached = pill.getAttribute('data-limit-reached') === '1';
        function tick() {
            if (rem <= 0) {
                pill.classList.add('expired');
                pill.textContent = limitReached
                    ? '⛔ El enlace caducó y alcanzaste el límite de 3 solicitudes en 24 horas.'
                    : '⏳ El enlace caducó. Ya puedes solicitar uno nuevo.';
                if (btnRetry && !limitReached) btnRetry.style.display = 'inline-block';
                return;
            }
            const m = String(Math.floor(rem / 60)).padStart(2, '0');
            const s = String(rem % 60).padStart(2, '0');
            txt.textContent = m + ':' + s;
            rem--;
            setTimeout(tick, 1000);
        }
        tick();
    })();

    // Formulario de nueva contraseña + temporizador + barra en tiempo real
    (function() {
        const passInput = document.getElementById('nueva_password');
        const confirmInput = document.getElementById('confirmar_password');
        const btnActualizar = document.getElementById('btnActualizar');
        const badge = document.getElementById('strengthBadge');
        const fill = document.getElementById('strengthFill');
        const matchHint = document.getElementById('matchHint');
        const charCount = document.getElementById('charCount');
        const timerPill = document.getElementById('timerPill');
        const timerText = document.getElementById('timerText');

        let enlaceExpirado = false;

        if (timerPill && timerText) {
            let remaining = parseInt(timerPill.getAttribute('data-seconds') || '0', 10);
            function renderTimer() {
                if (remaining <= 0) {
                    enlaceExpirado = true;
                    timerPill.classList.add('expired');
                    timerPill.innerHTML = '⛔ Este enlace ha caducado. <a href="recuperar.php" style="color:#b91c1c;text-decoration:underline;margin-left:4px;">Volver</a>';
                    if (btnActualizar) btnActualizar.disabled = true;
                    if (passInput) passInput.disabled = true;
                    if (confirmInput) confirmInput.disabled = true;
                    return;
                }
                const mins = String(Math.floor(remaining / 60)).padStart(2, '0');
                const secs = String(remaining % 60).padStart(2, '0');
                timerText.textContent = mins + ':' + secs;
                remaining--;
                setTimeout(renderTimer, 1000);
            }
            renderTimer();
        }

        if (!passInput || !confirmInput || !btnActualizar) return;

        function setReq(id, ok) {
            const el = document.getElementById(id);
            if (!el) return;
            const dot = el.querySelector('.req-dot');
            if (ok) {
                el.classList.add('ok');
                if (dot) dot.textContent = '✓';
            } else {
                el.classList.remove('ok');
                if (dot) dot.textContent = '○';
            }
        }

        function evaluar() {
            const pwd = passInput.value;
            const conf = confirmInput.value;
            const len = pwd.length;

            if (charCount) charCount.textContent = String(len);

            const hasLen = len >= 12;
            const hasUpper = /[A-Z]/.test(pwd);
            const hasLower = /[a-z]/.test(pwd);
            const hasNum = /[0-9]/.test(pwd);
            const hasSym = /[^A-Za-z0-9\s]/.test(pwd);

            setReq('reqLen', hasLen);
            setReq('reqUpper', hasUpper);
            setReq('reqLower', hasLower);
            setReq('reqNum', hasNum);
            setReq('reqSym', hasSym);

            const cumpleMinimos = hasLen && hasUpper && hasLower && hasNum && hasSym;
            let permitida = false;

            fill.className = 'strength-fill';
            badge.className = 'strength-badge';

            if (len === 0) {
                fill.style.width = '0%';
                badge.classList.add('badge-empty');
                badge.textContent = 'Sin evaluar';
            } else if (!cumpleMinimos) {
                // ROJO: Contraseña insegura -> NO permite cambiar
                const cumplidos = [hasLen, hasUpper, hasLower, hasNum, hasSym].filter(Boolean).length;
                const pct = Math.max(16, Math.min(35, cumplidos * 7));
                fill.style.width = pct + '%';
                fill.classList.add('fill-red');
                badge.classList.add('badge-red');
                badge.textContent = 'Contraseña insegura';
                permitida = false;
            } else {
                const numCount = (pwd.match(/[0-9]/g) || []).length;
                const symCount = (pwd.match(/[^A-Za-z0-9\s]/g) || []).length;
                const noRepeats = !(/(.)\1{2,}/.test(pwd));
                const esSegura = (len >= 16) || (len >= 14 && (numCount + symCount) >= 3 && noRepeats);

                if (esSegura) {
                    // VERDE: Contraseña segura -> SÍ permite cambiar
                    fill.style.width = '100%';
                    fill.classList.add('fill-green');
                    badge.classList.add('badge-green');
                    badge.textContent = 'Contraseña segura';
                } else {
                    // AMARILLO: Seguridad media -> SÍ permite cambiar
                    fill.style.width = '68%';
                    fill.classList.add('fill-yellow');
                    badge.classList.add('badge-yellow');
                    badge.textContent = 'Seguridad media';
                }
                permitida = true;
            }

            let coinciden = false;
            if (conf.length === 0) {
                matchHint.textContent = '';
                matchHint.className = 'match-hint';
            } else if (pwd === conf) {
                matchHint.textContent = '✓ Las contraseñas coinciden';
                matchHint.className = 'match-hint match-ok';
                coinciden = true;
            } else {
                matchHint.textContent = '✕ Las contraseñas no coinciden';
                matchHint.className = 'match-hint match-bad';
            }

            btnActualizar.disabled = enlaceExpirado || !permitida || !coinciden;
        }

        passInput.addEventListener('input', evaluar);
        confirmInput.addEventListener('input', evaluar);
        evaluar();
    })();
    </script>
</body>
</html>
