<?php
declare(strict_types=1);

require_once __DIR__ . '/php/db.php';
require_once __DIR__ . '/php/auth.php';
require_once __DIR__ . '/php/crypto.php';
require_once __DIR__ . '/php/validace.php';
require_once __DIR__ . '/php/layout.php';

$aktualniAdmin = vyzaduj_prihlaseni($pdo);
if (($aktualniAdmin['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Přístup odepřen. Tato sekce je pouze pro administrátory.');
}

$aktualniAdminId = (int)$aktualniAdmin['id'];
$chyby = [];
$upravaId = isset($_GET['upravit']) ? (int)$_GET['upravit'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_vyzaduj();

    $akce = (string)($_POST['akce'] ?? '');
    $ciloveId = (int)($_POST['uzivatel_id'] ?? 0);

    if ($ciloveId <= 0) {
        $chyby['obecne'] = 'Neplatné ID uživatele.';
    } else {
        // Rychlá změna role přímo z tabulky
        if ($akce === 'zmenit_roli') {
            $novaRole = (string)($_POST['role'] ?? 'user');
            if (!in_array($novaRole, ['user', 'admin'], true)) {
                $chyby['obecne'] = 'Neplatná role.';
            } elseif ($ciloveId === $aktualniAdminId && $novaRole !== 'admin') {
                $chyby['obecne'] = 'Nemůžeš odebrat administrátorská práva sám sobě.';
            } else {
                $stmt = $pdo->prepare('UPDATE uzivatele SET role = :role WHERE id = :id');
                $stmt->execute([
                    ':role' => $novaRole,
                    ':id' => $ciloveId,
                ]);
                flash('uspech', 'Role uživatele byla změněna.');
                header('Location: admin_uzivatele.php');
                exit;
            }
        }

        // Kompletní úprava údajů uživatele
        if ($akce === 'ulozit_udaje') {
            $upravaId = $ciloveId;

            $login = trim((string)($_POST['login'] ?? ''));
            $jmeno = trim((string)($_POST['jmeno'] ?? ''));
            $prijmeni = trim((string)($_POST['prijmeni'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $telefon = trim((string)($_POST['telefon'] ?? ''));
            $pohlavi = (string)($_POST['pohlavi'] ?? 'other');
            $role = (string)($_POST['role'] ?? 'user');
            $noveHeslo = (string)($_POST['nove_heslo'] ?? '');

            if ($login === '') {
                $chyby['login'] = 'Uživatelské jméno (login) nesmí být prázdné.';
            }
            if ($jmeno === '') {
                $chyby['jmeno'] = 'Jméno nesmí být prázdné.';
            }
            if ($prijmeni === '') {
                $chyby['prijmeni'] = 'Příjmení nesmí být prázdné.';
            }
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $chyby['email'] = 'Zadej platný e-mail.';
            }
            if ($telefon === '') {
                $chyby['telefon'] = 'Telefon nesmí být prázdný.';
            }
            if (!in_array($pohlavi, ['male', 'female', 'other'], true)) {
                $chyby['pohlavi'] = 'Neplatné pohlaví.';
            }
            if (!in_array($role, ['user', 'admin'], true)) {
                $chyby['role'] = 'Neplatná role.';
            }
            if ($ciloveId === $aktualniAdminId && $role !== 'admin') {
                $chyby['role'] = 'Nemůžeš odebrat administrátorská práva sám sobě.';
            }

            // Kontrola duplicity loginu u jiného účtu
            if ($chyby === []) {
                $kontrola = $pdo->prepare('SELECT id FROM uzivatele WHERE login = :login AND id != :id LIMIT 1');
                $kontrola->execute([
                    ':login' => $login,
                    ':id' => $ciloveId,
                ]);
                if ($kontrola->fetch()) {
                    $chyby['login'] = 'Tento login už používá jiný účet.';
                }
            }

            if ($chyby === []) {
                $emailSifra = encrypt($email);
                $telefonSifra = encrypt($telefon);

                if ($noveHeslo !== '') {
                    $hesloHash = password_hash($noveHeslo, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare('
                        UPDATE uzivatele
                        SET login = :login,
                            jmeno = :jmeno,
                            prijmeni = :prijmeni,
                            email = :email,
                            telefon = :telefon,
                            pohlavi = :pohlavi,
                            role = :role,
                            heslo = :heslo
                        WHERE id = :id
                    ');
                    $stmt->execute([
                        ':login' => $login,
                        ':jmeno' => $jmeno,
                        ':prijmeni' => $prijmeni,
                        ':email' => $emailSifra,
                        ':telefon' => $telefonSifra,
                        ':pohlavi' => $pohlavi,
                        ':role' => $role,
                        ':heslo' => $hesloHash,
                        ':id' => $ciloveId,
                    ]);
                } else {
                    $stmt = $pdo->prepare('
                        UPDATE uzivatele
                        SET login = :login,
                            jmeno = :jmeno,
                            prijmeni = :prijmeni,
                            email = :email,
                            telefon = :telefon,
                            pohlavi = :pohlavi,
                            role = :role
                        WHERE id = :id
                    ');
                    $stmt->execute([
                        ':login' => $login,
                        ':jmeno' => $jmeno,
                        ':prijmeni' => $prijmeni,
                        ':email' => $emailSifra,
                        ':telefon' => $telefonSifra,
                        ':pohlavi' => $pohlavi,
                        ':role' => $role,
                        ':id' => $ciloveId,
                    ]);
                }

                flash('uspech', 'Údaje uživatele byly uloženy.');
                header('Location: admin_uzivatele.php');
                exit;
            }
        }
    }
}

// Načtení všech uživatelů
$dotaz = $pdo->query('SELECT id, login, jmeno, prijmeni, email, telefon, pohlavi, role, vytvoreno FROM uzivatele ORDER BY id ASC');
$uzivatele = $dotaz->fetchAll(PDO::FETCH_ASSOC);

$upravovanyUzivatel = null;
foreach ($uzivatele as &$u) {
    try {
        $u['email_plain'] = !empty($u['email']) ? decrypt((string)$u['email']) : '';
    } catch (Throwable $e) {
        $u['email_plain'] = '(nelze dešifrovat)';
    }

    try {
        $u['telefon_plain'] = !empty($u['telefon']) ? decrypt((string)$u['telefon']) : '';
    } catch (Throwable $e) {
        $u['telefon_plain'] = '(nelze dešifrovat)';
    }

    if ((int)$u['id'] === $upravaId) {
        $upravovanyUzivatel = $u;
    }
}
unset($u);

hlavicka('Správa uživatelů', $aktualniAdmin, 'admin_uzivatele');
?>

<main class="w-full max-w-6xl mx-auto px-[4vw] pt-[140px] pb-20">
    <div class="mb-10">
        <h1 class="text-3xl sm:text-4xl font-black uppercase tracking-tight">Správa uživatelů</h1>
        <p class="text-white/50 text-sm mt-2">Přehled registrovaných účtů, úprava osobních údajů a správa administrátorských rolí.</p>
    </div>

    <?php if (isset($chyby['obecne'])): ?>
        <div class="bg-red-500/20 border border-red-500 text-red-200 px-4 py-3 rounded mb-6 text-sm font-bold">
            <?= h($chyby['obecne']) ?>
        </div>
    <?php endif; ?>

    <?php if ($upravovanyUzivatel !== null): ?>
        <section class="bg-epilogCard border border-white/10 p-6 sm:p-8 rounded mb-12">
            <div class="flex justify-between items-center mb-6">
                <h2 class="text-xl font-black uppercase">
                    Úprava uživatele: <?= h((string)$upravovanyUzivatel['login']) ?> <span class="text-white/40">#<?= (int)$upravovanyUzivatel['id'] ?></span>
                </h2>
                <a href="admin_uzivatele.php" class="tl-odkaz text-xs">Zavřít</a>
            </div>

            <form method="post" action="admin_uzivatele.php?upravit=<?= (int)$upravovanyUzivatel['id'] ?>">
                <?= csrf_pole() ?>
                <input type="hidden" name="akce" value="ulozit_udaje">
                <input type="hidden" name="uzivatel_id" value="<?= (int)$upravovanyUzivatel['id'] ?>">

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5 mb-6">
                    <div>
                        <label class="form-label" for="login">Login *</label>
                        <input type="text" id="login" name="login" required
                               value="<?= h((string)$upravovanyUzivatel['login']) ?>"
                               <?= pole_atributy($chyby, 'login', 'brutal-input') ?>>
                        <?= pole_chyba($chyby, 'login') ?>
                    </div>

                    <div>
                        <label class="form-label" for="jmeno">Jméno *</label>
                        <input type="text" id="jmeno" name="jmeno" required
                               value="<?= h((string)$upravovanyUzivatel['jmeno']) ?>"
                               <?= pole_atributy($chyby, 'jmeno', 'brutal-input') ?>>
                        <?= pole_chyba($chyby, 'jmeno') ?>
                    </div>

                    <div>
                        <label class="form-label" for="prijmeni">Příjmení *</label>
                        <input type="text" id="prijmeni" name="prijmeni" required
                               value="<?= h((string)$upravovanyUzivatel['prijmeni']) ?>"
                               <?= pole_atributy($chyby, 'prijmeni', 'brutal-input') ?>>
                        <?= pole_chyba($chyby, 'prijmeni') ?>
                    </div>

                    <div>
                        <label class="form-label" for="email">E-mail *</label>
                        <input type="email" id="email" name="email" required
                               value="<?= h($upravovanyUzivatel['email_plain']) ?>"
                               <?= pole_atributy($chyby, 'email', 'brutal-input') ?>>
                        <?= pole_chyba($chyby, 'email') ?>
                    </div>

                    <div>
                        <label class="form-label" for="telefon">Telefon *</label>
                        <input type="text" id="telefon" name="telefon" required
                               value="<?= h($upravovanyUzivatel['telefon_plain']) ?>"
                               <?= pole_atributy($chyby, 'telefon', 'brutal-input') ?>>
                        <?= pole_chyba($chyby, 'telefon') ?>
                    </div>

                    <div>
                        <label class="form-label" for="pohlavi">Pohlaví</label>
                        <select id="pohlavi" name="pohlavi" <?= pole_atributy($chyby, 'pohlavi', 'brutal-input') ?>>
                            <option value="male" <?= ($upravovanyUzivatel['pohlavi'] === 'male') ? 'selected' : '' ?>>Muž</option>
                            <option value="female" <?= ($upravovanyUzivatel['pohlavi'] === 'female') ? 'selected' : '' ?>>Žena</option>
                            <option value="other" <?= ($upravovanyUzivatel['pohlavi'] === 'other') ? 'selected' : '' ?>>Jiné</option>
                        </select>
                        <?= pole_chyba($chyby, 'pohlavi') ?>
                    </div>

                    <div>
                        <label class="form-label" for="role">Role</label>
                        <select id="role" name="role" <?= pole_atributy($chyby, 'role', 'brutal-input') ?>>
                            <option value="user" <?= ($upravovanyUzivatel['role'] === 'user') ? 'selected' : '' ?>>Uživatel (user)</option>
                            <option value="admin" <?= ($upravovanyUzivatel['role'] === 'admin') ? 'selected' : '' ?>>Administrátor (admin)</option>
                        </select>
                        <?= pole_chyba($chyby, 'role') ?>
                    </div>

                    <div class="sm:col-span-2">
                        <label class="form-label" for="nove_heslo">Nové heslo (nepovinné)</label>
                        <input type="password" id="nove_heslo" name="nove_heslo"
                               placeholder="Ponech prázdné, pokud heslo nechceš měnit"
                               class="brutal-input">
                    </div>
                </div>

                <div class="flex flex-wrap gap-4">
                    <button type="submit" class="tl tl-primarni cursor-pointer">Uložit změny</button>
                    <a href="admin_uzivatele.php" class="tl">Zrušit</a>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <div class="overflow-x-auto border border-white/10 rounded">
        <table class="w-full text-left border-collapse">
            <thead>
                <tr class="border-b border-white/10 bg-epilogCard text-xs uppercase tracking-wider text-white/60">
                    <th class="p-4">ID</th>
                    <th class="p-4">Login</th>
                    <th class="p-4">Jméno a příjmení</th>
                    <th class="p-4">E-mail</th>
                    <th class="p-4">Telefon</th>
                    <th class="p-4">Role</th>
                    <th class="p-4 text-right">Akce</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5 text-sm">
                <?php foreach ($uzivatele as $uzivatel): ?>
                    <?php
                        $id = (int)$uzivatel['id'];
                        $jeAdmin = ($uzivatel['role'] === 'admin');
                        $celeJmeno = trim((string)$uzivatel['jmeno'] . ' ' . (string)$uzivatel['prijmeni']);
                    ?>
                    <tr class="hover:bg-white/[0.02] transition-colors">
                        <td class="p-4 text-white/40 font-mono">#<?= $id ?></td>
                        <td class="p-4 font-bold">
                            <?= h((string)$uzivatel['login']) ?>
                            <?php if ($id === $aktualniAdminId): ?>
                                <span class="text-xs text-white/40 font-normal ml-1">(ty)</span>
                            <?php endif; ?>
                        </td>
                        <td class="p-4 text-white/80"><?= h($celeJmeno) ?></td>
                        <td class="p-4 text-white/80"><?= h($uzivatel['email_plain']) ?></td>
                        <td class="p-4 text-white/80"><?= h($uzivatel['telefon_plain']) ?></td>
                        <td class="p-4">
                            <?php if ($jeAdmin): ?>
                                <span class="inline-block px-2 py-0.5 text-xs font-black uppercase tracking-wider bg-white text-epilogBg rounded">admin</span>
                            <?php else: ?>
                                <span class="inline-block px-2 py-0.5 text-xs font-bold uppercase tracking-wider bg-white/10 text-white/70 rounded">user</span>
                            <?php endif; ?>
                        </td>
                        <td class="p-4">
                            <div class="flex justify-end items-center gap-2 flex-wrap">
                                <a href="admin_uzivatele.php?upravit=<?= $id ?>" class="tl text-xs py-1.5 px-3">Upravit</a>

                                <?php if ($id !== $aktualniAdminId): ?>
                                    <form method="post" action="admin_uzivatele.php" class="m-0">
                                        <?= csrf_pole() ?>
                                        <input type="hidden" name="akce" value="zmenit_roli">
                                        <input type="hidden" name="uzivatel_id" value="<?= $id ?>">
                                        <?php if ($jeAdmin): ?>
                                            <input type="hidden" name="role" value="user">
                                            <button type="submit" class="tl tl-nebezpecne text-xs py-1.5 px-3 cursor-pointer">Na user</button>
                                        <?php else: ?>
                                            <input type="hidden" name="role" value="admin">
                                            <button type="submit" class="tl text-xs py-1.5 px-3 cursor-pointer">Na admin</button>
                                        <?php endif; ?>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</main>

<?php paticka(); ?>