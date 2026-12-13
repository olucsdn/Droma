<?php
require_once "src/Security.php";
require_once "src/RateLimiter.php";
require_once "config/database.php";
require_once "src/Mailer.php";

Security::initSession();

if (!empty($_SESSION['user_id'])) {
    header("Location: ./");
    exit;
}

$flash = Security::consumeFlash();
$erro = $_GET['erro'] ?? (($flash['type'] ?? '') === 'erro' ? ($flash['message'] ?? '') : '');
$sucesso = $_GET['sucesso'] ?? (($flash['type'] ?? '') === 'sucesso' ? ($flash['message'] ?? '') : '');

$clientIp = RateLimiter::getClientIp();
$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$email = Security::normalizeEmail($_GET['email'] ?? $_POST['email'] ?? '');
$codigo = preg_replace('/\D/', '', trim($_POST['codigo'] ?? ''));
$isTokenMode = ($token !== '' && ($_POST['action'] ?? '') !== 'resend_code');
$user = null;

Security::ensurePasswordResetColumns($pdo);

if ($isTokenMode) {
    try {
        $stmt = $pdo->prepare("SELECT id, name, email, reset_expires_at FROM users WHERE reset_token = ?");
        $stmt->execute([$token]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            $erro = 'Este link de recuperação é inválido ou já foi utilizado anteriormente.';
        } elseif (strtotime((string)$user['reset_expires_at']) < time()) {
            $erro = 'Este link de recuperação expirou. Por motivos de segurança, solicite um novo código.';
            $user = null;
        }
    } catch (PDOException $e) {
        error_log("[Reset Password Error] " . $e->getMessage());
        $erro = 'Ocorreu um erro no servidor ao validar a solicitação. Tente novamente mais tarde.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend_code') {
    Security::ensureNormalizedEmails($pdo);
    $rateCheckResend = RateLimiter::check($pdo, 'recover_password', $clientIp, 3, 600, 900);

    if (!$rateCheckResend['allowed']) {
        $erro = $rateCheckResend['message'];
    } elseif (!Security::validateCsrf($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada ou requisição inválida. Tente novamente.';
    } elseif (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erro = 'Informe um endereço de e-mail válido para reenviar o código.';
    } elseif (!Mailer::hasConfiguredTransport()) {
        $erro = 'O envio de e-mail não está configurado no servidor. Configure BREVO_API_KEY, RESEND_API_KEY ou SMTP_USER/SMTP_PASS.';
    } else {
        RateLimiter::hit($pdo, 'recover_password', $clientIp, 3, 600, 900);
        try {
            $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE LOWER(TRIM(email)) = ?");
            $stmt->execute([$email]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);

            $enviado = true;
            if ($u) {
                $novoCodigo = sprintf("%06d", random_int(100000, 999999));
                $codeHash = Security::hashResetCode((int)$u['id'], $novoCodigo);
                $expiresAt = date('Y-m-d H:i:s', time() + 900);

                $upd = $pdo->prepare("UPDATE users SET reset_token = ?, reset_expires_at = ?, reset_attempts = 0 WHERE id = ?");
                $upd->execute([$codeHash, $expiresAt, $u['id']]);

                $enviado = Mailer::sendPasswordResetCode($u['email'], $u['name'], $novoCodigo);
            }

            if ($enviado) {
                $sucesso = 'Se este e-mail estiver cadastrado, um novo código de 6 dígitos foi enviado para sua caixa de entrada (verifique também o Spam).';
            } else {
                $erro = 'Houve uma falha ao enviar o código por e-mail. Verifique a configuração do provedor de e-mail no servidor.';
            }
        } catch (Throwable $e) {
            error_log("[Reset Resend Code Error] " . $e->getMessage());
            $erro = 'Erro ao reenviar o código no momento. Tente novamente mais tarde.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $isTokenMode && $user) {
    if (!Security::validateCsrf($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada ou requisição inválida. Tente novamente.';
    } else {
        $novaSenha = $_POST['nova_senha'] ?? '';
        $confirmarSenha = $_POST['confirmar_senha'] ?? '';

        if (empty($novaSenha) || empty($confirmarSenha)) {
            $erro = 'Por favor, preencha todos os campos.';
        } elseif (($pwdValidation = Security::validatePasswordStrength($novaSenha, $user['name'] ?? '', $user['email'] ?? '')) && !$pwdValidation['valido']) {
            $erro = $pwdValidation['erro'];
        } elseif ($novaSenha !== $confirmarSenha) {
            $erro = 'As senhas digitadas não conferem. Verifique e tente novamente.';
        } else {
            try {
                $hash = Security::hashPassword($novaSenha);
                $upd = $pdo->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_expires_at = NULL, reset_attempts = 0, remember_token = NULL WHERE id = ?");
                $upd->execute([$hash, $user['id']]);

                Security::revokeAllSessions($pdo, (int)$user['id']);

                try {
                    Mailer::sendSecurityPasswordChanged($user['email'], $user['name']);
                } catch (Throwable $mailEx) {
                    error_log("[Reset Password Alert Mailer Error] " . $mailEx->getMessage());
                }

                Security::flashRedirect('login', 'sucesso', 'Sua senha foi redefinida com sucesso! Você já pode entrar com a nova senha.');
            } catch (PDOException $e) {
                error_log("[Reset Password Update Error] " . $e->getMessage());
                $erro = 'Erro ao atualizar a senha no banco de dados. Tente novamente mais tarde.';
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isTokenMode) {
    Security::ensureNormalizedEmails($pdo);
    $resetRateKey = $clientIp . ':' . $email;
    $rateCheck = RateLimiter::check($pdo, 'reset_code', $resetRateKey, 5, 600, 900);

    $novaSenha = $_POST['nova_senha'] ?? '';
    $confirmarSenha = $_POST['confirmar_senha'] ?? '';

    if (!$rateCheck['allowed']) {
        $erro = $rateCheck['message'];
    } elseif (!Security::validateCsrf($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada ou requisição inválida. Tente novamente.';
    } elseif (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erro = 'Informe o seu e-mail cadastrado.';
    } elseif (strlen($codigo) !== 6 || !ctype_digit($codigo)) {
        $erro = 'O código de verificação deve conter exatamente 6 dígitos numéricos.';
    } elseif (empty($novaSenha) || empty($confirmarSenha)) {
        $erro = 'Por favor, preencha a nova senha e a confirmação.';
    } elseif (($pwdValidation = Security::validatePasswordStrength($novaSenha, '', $email)) && !$pwdValidation['valido']) {
        $erro = $pwdValidation['erro'];
    } elseif ($novaSenha !== $confirmarSenha) {
        $erro = 'As senhas digitadas não conferem. Verifique e tente novamente.';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT id, name, email, reset_token, reset_expires_at, reset_attempts FROM users WHERE LOWER(TRIM(email)) = ?");
            $stmt->execute([$email]);
            $found = $stmt->fetch(PDO::FETCH_ASSOC);

            $expirado = ($found && !empty($found['reset_expires_at']) && strtotime((string)$found['reset_expires_at']) < time());
            $tentativasEsgotadas = ($found && (int)($found['reset_attempts'] ?? 0) >= 5);
            $expectedHash = ($found && !empty($found['reset_token'])) ? (string)$found['reset_token'] : str_repeat('0', 64);
            $providedHash = Security::hashResetCode((int)($found['id'] ?? 0), $codigo);
            $codeValid = ($found !== false) && !empty($found['reset_token']) && !$expirado && !$tentativasEsgotadas && hash_equals($expectedHash, $providedHash);

            if (!$codeValid) {
                if ($found && !empty($found['reset_token']) && !$expirado && !$tentativasEsgotadas) {
                    $novasTentativas = (int)($found['reset_attempts'] ?? 0) + 1;
                    if ($novasTentativas >= 5) {
                        $pdo->prepare("UPDATE users SET reset_token = NULL, reset_attempts = 5 WHERE id = ?")->execute([$found['id']]);
                    } else {
                        $pdo->prepare("UPDATE users SET reset_attempts = ? WHERE id = ?")->execute([$novasTentativas, $found['id']]);
                    }
                }
                $rateHit = RateLimiter::hit($pdo, 'reset_code', $resetRateKey, 5, 600, 900);
                if (!$rateHit['allowed']) {
                    $erro = $rateHit['message'];
                } elseif ($expirado || $tentativasEsgotadas) {
                    $erro = 'Este código expirou ou excedeu o limite de tentativas. Solicite um novo código.';
                } else {
                    $restantes = $rateHit['remaining'];
                    $avisoTentativas = ($restantes <= 2 && $restantes > 0) ? " (Você tem mais {$restantes} tentativa(s) antes do bloqueio temporário)" : "";
                    $erro = 'Código de verificação incorreto ou e-mail inválido. Confira os dados ou solicite um novo código.' . $avisoTentativas;
                }
            } elseif (($fullPwdCheck = Security::validatePasswordStrength($novaSenha, $found['name'] ?? '', $found['email'] ?? '')) && !$fullPwdCheck['valido']) {
                $erro = $fullPwdCheck['erro'];
            } else {
                RateLimiter::clear($pdo, 'reset_code', $resetRateKey);
                $hash = Security::hashPassword($novaSenha);
                $upd = $pdo->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_expires_at = NULL, reset_attempts = 0, remember_token = NULL WHERE id = ?");
                $upd->execute([$hash, $found['id']]);

                Security::revokeAllSessions($pdo, (int)$found['id']);

                try {
                    Mailer::sendSecurityPasswordChanged($found['email'], $found['name']);
                } catch (Throwable $mailEx) {
                    error_log("[Reset Password Alert Mailer Error] " . $mailEx->getMessage());
                }

                Security::flashRedirect('login', 'sucesso', 'Sua senha foi redefinida com sucesso! Você já pode entrar com a nova senha.');
            }
        } catch (Throwable $e) {
            error_log("[Reset Password Code Update Error] " . $e->getMessage());
            $erro = 'Erro ao atualizar a senha no banco de dados. Tente novamente mais tarde.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR" data-theme="dark" data-theme-fixed="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php 
    $dromaFixedDark = true;
    require_once "includes/head_favicons.php"; 
    ?>
    <link rel="stylesheet" href="assets/css/style_login.css?v=<?= filemtime('assets/css/style_login.css') ?>">
    <title>Droma - Redefinir Senha</title>
</head>
<body>

<div class="brand-header">
    <div class="brand-icon">D</div>
    <div class="brand-text">Droma<span>.</span></div>
</div>

<div>
    <h1>Nova Senha</h1>
    <p class="subtitulo-auth">
        <?php if ($isTokenMode): ?>
            Cadastre uma nova senha de acesso para sua conta
        <?php elseif (!empty($email)): ?>
            Informe o código de 6 dígitos enviado para <strong style="color: var(--color-gold);"><?= htmlspecialchars($email) ?></strong> e sua nova senha
        <?php else: ?>
            Informe seu e-mail, o código de 6 dígitos recebido e sua nova senha
        <?php endif; ?>
    </p>

    <?php if (!empty($erro)): ?>
        <div class="alerta alerta-erro">
            <?= htmlspecialchars($erro) ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($sucesso)): ?>
        <div class="alerta alerta-sucesso">
            <?= htmlspecialchars($sucesso) ?>
        </div>
    <?php endif; ?>

    <?php if ($isTokenMode && $user): ?>
        <div class="login">
            <form action="reset_password" method="POST">
                <?= Security::csrfField() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                
                <input type="password" name="nova_senha" id="nova_senha" placeholder="Nova senha (mínimo 8 caracteres)" minlength="8" required autofocus data-password-meter>
                <div class="password-meter-wrap" id="password-meter-nova_senha" aria-live="polite">
                    <div class="password-meter-bar">
                        <div class="password-meter-fill"></div>
                    </div>
                    <div class="password-meter-info">
                        <span class="password-meter-text">Mínimo de 8 caracteres</span>
                        <span class="password-meter-rules">
                            <span class="rule-item" data-rule="length">8+ chars</span>
                            <span class="rule-item" data-rule="upper">A-Z</span>
                            <span class="rule-item" data-rule="lower">a-z</span>
                            <span class="rule-item" data-rule="number">0-9</span>
                        </span>
                    </div>
                </div>
                <input type="password" name="confirmar_senha" placeholder="Confirme a nova senha" minlength="8" required>
                <button type="submit">Salvar nova senha</button>
            </form>
        </div>
        <div class="outro">
            <button type="button" onclick="window.location.href='login'">Cancelar e Voltar</button>
        </div>
    <?php elseif ($isTokenMode): ?>
        <div class="outro" style="margin-top: 20px;">
            <button type="button" onclick="window.location.href='recover'">Solicitar novo código</button>
            <button type="button" onclick="window.location.href='login'">Voltar ao Login</button>
        </div>
    <?php else: ?>
        <div class="login">
            <form action="reset_password" method="POST">
                <?= Security::csrfField() ?>
                <input type="hidden" name="action" value="reset_with_code">

                <input type="email" name="email" id="reset-email" placeholder="Seu e-mail cadastrado" value="<?= htmlspecialchars($email) ?>" required autocapitalize="none" autocorrect="off" spellcheck="false" autocomplete="email">

                <label style="font-size: 12px; font-weight: 600; color: var(--color-text-secondary); text-align: center; display: block; margin-bottom: 6px;">
                    CÓDIGO DE 6 DÍGITOS
                </label>
                <input type="text"
                       name="codigo"
                       id="input-codigo-reset"
                       class="input-codigo-verificacao"
                       inputmode="numeric"
                       pattern="[0-9]{6}"
                       maxlength="6"
                       placeholder="------"
                       value="<?= htmlspecialchars($codigo) ?>"
                       required
                       <?= !empty($email) ? 'autofocus' : '' ?>
                       autocomplete="one-time-code">

                <input type="password" name="nova_senha" id="nova_senha" placeholder="Nova senha (mínimo 8 caracteres)" minlength="8" required data-password-meter autocomplete="new-password">
                <div class="password-meter-wrap" id="password-meter-nova_senha" aria-live="polite">
                    <div class="password-meter-bar">
                        <div class="password-meter-fill"></div>
                    </div>
                    <div class="password-meter-info">
                        <span class="password-meter-text">Mínimo de 8 caracteres</span>
                        <span class="password-meter-rules">
                            <span class="rule-item" data-rule="length">8+ chars</span>
                            <span class="rule-item" data-rule="upper">A-Z</span>
                            <span class="rule-item" data-rule="lower">a-z</span>
                            <span class="rule-item" data-rule="number">0-9</span>
                        </span>
                    </div>
                </div>
                <input type="password" name="confirmar_senha" placeholder="Confirme a nova senha" minlength="8" required autocomplete="new-password">
                <button type="submit">Redefinir senha</button>
            </form>

            <form action="reset_password" method="POST" id="form-resend-reset" style="margin-top: 14px; text-align: center;">
                <?= Security::csrfField() ?>
                <input type="hidden" name="action" value="resend_code">
                <input type="hidden" name="email" id="resend-email-hidden" value="<?= htmlspecialchars($email) ?>">
                <button type="submit" style="background: none; border: none; color: var(--color-gold); font-size: 13px; font-weight: 600; text-decoration: underline; cursor: pointer; padding: 6px 12px;">
                    ✉️ Não recebeu? Reenviar código
                </button>
            </form>
        </div>
        <div class="outro">
            <button type="button" onclick="window.location.href='recover'">Alterar e-mail</button>
            <button type="button" onclick="window.location.href='login'">Voltar ao Login</button>
        </div>
    <?php endif; ?>
</div>

<script src="js/password-meter.js?v=<?= filemtime('js/password-meter.js') ?>" defer></script>
<script>
(function() {
    var codeInput = document.getElementById('input-codigo-reset');
    if (codeInput) {
        codeInput.addEventListener('input', function() {
            this.value = this.value.replace(/\D/g, '').slice(0, 6);
        });
    }
    var emailInput = document.getElementById('reset-email');
    var resendHidden = document.getElementById('resend-email-hidden');
    var resendForm = document.getElementById('form-resend-reset');
    if (emailInput && resendHidden && resendForm) {
        resendForm.addEventListener('submit', function() {
            resendHidden.value = emailInput.value.trim();
        });
    }
})();
</script>
</body>
</html>
