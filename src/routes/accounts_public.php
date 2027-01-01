<?php
// Student accounts: sign up, log in/out. Included from public/index.php (shares $method, $decoded,
// redirect(), requireCsrf(), notFound()). Everything here is a 404 while the teacher has accounts switched off.
// No email verification; passwords are hashed in Accounts. The page for logged-in students is the home page.

if ($decoded === [] || $decoded[0] !== 'account') {
    return;
}
if (!Accounts::isEnabled()) {
    notFound();
}

$accountPage = function (string $template, array $vars = []) {
    $lang = I18n::defaultLang();
    View::render($template, $vars + ['registrationOpen' => Accounts::registrationOpen(), 'lang' => $lang, 'title' => I18n::ui('Student account'), 'bodyClass' => 'page-account']);
    exit;
};

if (count($decoded) === 2 && in_array($decoded[1], ['login', 'register'], true)) {
    $kind = $decoded[1];
    if (Accounts::current() !== null) {
        redirect('/');
    }
    if ($kind === 'register' && !Accounts::registrationOpen()) {
        redirect('/account/login'); // the teacher turned self-registration off: log in only
    }
    if ($method === 'GET') {
        $accountPage('account_' . $kind, ['error' => null, 'email' => '', 'notice' => $_SESSION['account_notice'] ?? null]);
    }
    if ($method === 'POST') {
        requireCsrf();
        $email = (string)($_POST['email'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        try {
            if ($kind === 'register') {
                // A class registers together from one address, so this is a ceiling for abuse, not for a classroom.
                if (!Throttle::allow('register-ip', ClientIp::get(), 100, 3600)) {
                    throw new StorageException(I18n::ui('Too many accounts were created from this network. Try again later.'));
                }
                if ($password !== (string)($_POST['password2'] ?? '')) {
                    throw new StorageException(I18n::ui('The passwords do not match.'));
                }
                $id = Accounts::register($email, $password);
            } else {
                $id = Accounts::verify($email, $password);
                if ($id === null) {
                    throw new StorageException(I18n::ui('Wrong email or password, or too many attempts. Try again later.'));
                }
            }
        } catch (StorageException $e) {
            $accountPage('account_' . $kind, ['error' => $e->getMessage(), 'email' => $email, 'notice' => null]);
        }
        Accounts::login($id, $password);
        unset($_SESSION['account_notice']);
        redirect('/');
    }
}

if ($decoded === ['account', 'password']) {
    $acc = Accounts::current();
    if ($acc === null) {
        redirect('/account/login');
    }
    $forced = Accounts::mustChangePassword();
    if ($method === 'GET') {
        $accountPage('account_password', ['error' => null, 'forced' => $forced, 'done' => !empty($_GET['done'])]);
    }
    if ($method === 'POST') {
        requireCsrf();
        try {
            Accounts::changePassword((string)$acc['id'], (string)($_POST['current'] ?? ''), (string)($_POST['password'] ?? ''), (string)($_POST['password2'] ?? ''));
        } catch (StorageException $e) {
            $accountPage('account_password', ['error' => $e->getMessage(), 'forced' => $forced, 'done' => false]);
        }
        redirect($forced ? '/' : '/account/password?done=1');
    }
}

if ($method === 'POST' && $decoded === ['account', 'logout']) {
    requireCsrf();
    Accounts::logout();
    redirect('/');
}

notFound();
