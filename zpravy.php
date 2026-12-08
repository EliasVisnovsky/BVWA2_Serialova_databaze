<?php
declare(strict_types=1);

/**
 * Schránka přijatých zpráv a oznámení přihlášeného uživatele (tabulka `zpravy`, notifikace v `notifikace`).
 * Předmět i text jsou v DB šifrované (php/crypto.php) a dešifrují se až tady.
 * Otevření stránky označí zprávy a notifikace jako přečtené.
 * Uživatel může napsat zprávu jinému uživateli (podle loginu), odpovědět na přijatou zprávu
 * a smazat přijatou i odeslanou zprávu (každý jen ze své schránky).
 */

require __DIR__ . '/php/db.php';
require __DIR__ . '/php/auth.php';
require __DIR__ . '/php/crypto.php';
require __DIR__ . '/php/layout.php';
require __DIR__ . '/php/validace.php';   // registrace_trim(), HLASKA_POVINNE

$uzivatel = vyzaduj_prihlaseni($pdo);
$uid = (int)$uzivatel['id'];

const ZPRAVA_PREDMET_MAX = 100;
const ZPRAVA_TEXT_MAX    = 2000;

$hodnoty = ['komu' => '', 'predmet' => '', 'text' => ''];
$chyby = [];

// ---------- odpověď na zprávu: ?odpoved=ID předvyplní příjemce a předmět ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['odpoved'])) {
    $idOdpovedi = filter_var($_GET['odpoved'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($idOdpovedi !== false) {
        // WHERE prijemce_id = ? zaručí, že jde odpovědět jen na zprávu určenou mně
        $stmt = $pdo->prepare(
            'SELECT z.predmet, u.login FROM zpravy z JOIN uzivatele u ON u.id = z.odesilatel_id
              WHERE z.id = ? AND z.prijemce_id = ? AND z.smazal_prijemce = 0'
        );
        $stmt->execute([$idOdpovedi, $uid]);
        if ($puvodni = $stmt->fetch()) {
            try {
                $predmet = decrypt((string)$puvodni['predmet']);
                $hodnoty['komu'] = (string)$puvodni['login'];
                $hodnoty['predmet'] = mb_substr(str_starts_with($predmet, 'Re: ') ? $predmet : 'Re: ' . $predmet, 0, ZPRAVA_PREDMET_MAX, 'UTF-8');
            } catch (Throwable $e) {
                error_log('zpravy.php (odpověď): ' . $e->getMessage());
            }
        }
    }
}

// ---------- akce (POST): smazání, odeslání ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_vyzaduj();
    $akce = (string)($_POST['akce'] ?? 'smaz');

    if ($akce === 'smaz') {
        $id = filter_var($_POST['zprava_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false && $id !== null) {
            // WHERE prijemce_id = ? zaručí, že jde smazat jen zprávu určenou mně
            $stmt = $pdo->prepare('UPDATE zpravy SET smazal_prijemce = 1, precteno = 1 WHERE id = ? AND prijemce_id = ?');
            $stmt->execute([$id, $uid]);
            if ($stmt->rowCount() > 0) {
                $pdo->prepare('UPDATE notifikace SET precteno = 1 WHERE zprava_id = ? AND uzivatel_id = ?')->execute([$id, $uid]);
                flash('ok', 'Zpráva byla smazána.');
            }
        }
        header('Location: zpravy.php');
        exit;
    }

    if ($akce === 'smaz_odeslane') {
        // Hromadné oznámení = víc řádků (po jednom pro každého příjemce), proto se maže seznam id najednou.
        $ids = array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))), static fn(int $i): bool => $i > 0);
        $ids = array_slice(array_values(array_unique($ids)), 0, 500);
        if ($ids) {
            $otazniky = implode(',', array_fill(0, count($ids), '?'));
            // odesilatel_id = ? zaručí, že jde smazat jen zprávu, kterou jsem poslal já
            $pdo->prepare("UPDATE zpravy SET smazal_odesilatel = 1 WHERE odesilatel_id = ? AND id IN ($otazniky)")
                ->execute(array_merge([$uid], $ids));
            flash('ok', 'Odeslaná zpráva byla odstraněna z vašeho seznamu.');
        }
        header('Location: zpravy.php');
        exit;
    }

    if ($akce === 'posli') {
        $hodnoty['komu']    = registrace_trim((string)($_POST['komu'] ?? ''));
        $hodnoty['predmet'] = registrace_trim((string)($_POST['predmet'] ?? ''));
        $hodnoty['text']    = registrace_trim(str_replace("\r\n", "\n", (string)($_POST['text'] ?? '')));

        $prijemce = false;
        if ($hodnoty['komu'] === '') {
            $chyby['komu'] = HLASKA_POVINNE;
        } else {
            $stmt = $pdo->prepare('SELECT id, jmeno, prijmeni FROM uzivatele WHERE login = ?');   // login je COLLATE NOCASE
            $stmt->execute([$hodnoty['komu']]);
            $prijemce = $stmt->fetch();
            if ($prijemce === false) {
                $chyby['komu'] = 'Uživatel s tímto loginem neexistuje.';
            } elseif ((int)$prijemce['id'] === $uid) {
                $chyby['komu'] = 'Zprávu nemůžete poslat sami sobě.';
            }
        }
        if ($hodnoty['predmet'] === '') {
            $chyby['predmet'] = HLASKA_POVINNE;
        } elseif (mb_strlen($hodnoty['predmet'], 'UTF-8') > ZPRAVA_PREDMET_MAX) {
            $chyby['predmet'] = 'Předmět může mít nejvýše ' . ZPRAVA_PREDMET_MAX . ' znaků.';
        }
        if ($hodnoty['text'] === '') {
            $chyby['text'] = HLASKA_POVINNE;
        } elseif (mb_strlen($hodnoty['text'], 'UTF-8') > ZPRAVA_TEXT_MAX) {
            $chyby['text'] = 'Text může mít nejvýše ' . ZPRAVA_TEXT_MAX . ' znaků.';
        }

        if (!$chyby) {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO zpravy (odesilatel_id, prijemce_id, predmet, sifrovany_text) VALUES (?, ?, ?, ?)')
                    ->execute([$uid, (int)$prijemce['id'], encrypt($hodnoty['predmet']), encrypt($hodnoty['text'])]);
                $pdo->prepare('INSERT INTO notifikace (uzivatel_id, zprava_id, obsah_notifikace) VALUES (?, ?, ?)')
                    ->execute([(int)$prijemce['id'], (int)$pdo->lastInsertId(), 'Nová zpráva od ' . $uzivatel['jmeno'] . ' ' . $uzivatel['prijmeni']]);
                $pdo->commit();
                flash('ok', 'Zpráva byla odeslána uživateli ' . $prijemce['jmeno'] . ' ' . $prijemce['prijmeni'] . '.');
                header('Location: zpravy.php');
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('zpravy.php: ' . $e->getMessage());
                $chyby['_obecna'] = 'Zprávu se nepodařilo odeslat, zkuste to prosím později.';
            }
        }
        // při chybě se stránka vykreslí znovu (bez přesměrování), ať uživatel nepřijde o napsaný text
    } else {
        flash('chyba', 'Neznámá akce.');
        header('Location: zpravy.php');
        exit;
    }
}

// ---------- načtení ----------
$stmt = $pdo->prepare(
    'SELECT z.id, z.predmet, z.sifrovany_text, z.cas_odeslani, z.precteno, u.jmeno, u.prijmeni, u.role
       FROM zpravy z
       JOIN uzivatele u ON u.id = z.odesilatel_id
      WHERE z.prijemce_id = ? AND z.smazal_prijemce = 0
      ORDER BY z.cas_odeslani DESC, z.id DESC
      LIMIT 100'
);
$stmt->execute([$uid]);
$zpravy = [];
foreach ($stmt->fetchAll() as $r) {
    try {
        $r['predmet'] = decrypt((string)$r['predmet']);
        $r['text'] = decrypt((string)$r['sifrovany_text']);
    } catch (Throwable $e) {
        error_log('zpravy.php: ' . $e->getMessage());
        $r['predmet'] = '(zprávu se nepodařilo dešifrovat)';
        $r['text'] = '';
    }
    $zpravy[] = $r;
}
$novych = count(array_filter($zpravy, static fn(array $z): bool => (int)$z['precteno'] === 0));

// Systémové notifikace bez zprávy (např. uvítání) – dřív se počítaly do odznaku, ale nebylo je kde přečíst.
$stmt = $pdo->prepare('SELECT id, obsah_notifikace, cas_vytvoreni, precteno FROM notifikace WHERE uzivatel_id = ? AND zprava_id IS NULL ORDER BY cas_vytvoreni DESC, id DESC LIMIT 20');
$stmt->execute([$uid]);
$systemove = $stmt->fetchAll();
$novych += count(array_filter($systemove, static fn(array $n): bool => (int)$n['precteno'] === 0));

// ---------- odeslané zprávy / oznámení ----------
// Hromadné oznámení má pro každého příjemce zvláštní (jinak zašifrovaný) řádek, proto se po dešifrování
// slučují řádky se stejným časem, předmětem a textem do jedné položky s počtem příjemců.
$stmt = $pdo->prepare(
    'SELECT z.id, z.predmet, z.sifrovany_text, z.cas_odeslani, u.jmeno, u.prijmeni
       FROM zpravy z
       JOIN uzivatele u ON u.id = z.prijemce_id
      WHERE z.odesilatel_id = ? AND z.smazal_odesilatel = 0
      ORDER BY z.cas_odeslani DESC, z.id DESC
      LIMIT 500'
);
$stmt->execute([$uid]);
$odeslane = [];
foreach ($stmt->fetchAll() as $r) {
    try {
        $predmet = decrypt((string)$r['predmet']);
        $text = decrypt((string)$r['sifrovany_text']);
    } catch (Throwable $e) {
        error_log('zpravy.php (odeslané): ' . $e->getMessage());
        continue;
    }
    $klic = $r['cas_odeslani'] . "\0" . $predmet . "\0" . $text;
    if (!isset($odeslane[$klic])) {
        $odeslane[$klic] = ['predmet' => $predmet, 'text' => $text, 'cas_odeslani' => $r['cas_odeslani'], 'prijemci' => [], 'ids' => []];
    }
    $odeslane[$klic]['prijemci'][] = $r['jmeno'] . ' ' . $r['prijmeni'];
    $odeslane[$klic]['ids'][] = (int)$r['id'];
}
$odeslane = array_slice(array_values($odeslane), 0, 20);

$pdo->prepare('UPDATE zpravy SET precteno = 1 WHERE prijemce_id = ? AND precteno = 0')->execute([$uid]);
$pdo->prepare('UPDATE notifikace SET precteno = 1 WHERE uzivatel_id = ? AND precteno = 0')->execute([$uid]);

/** Čas z DB (UTC) -> "12. 9. 2026 14:05" v pražském čase. */
function cas_cs(?string $utc): string
{
    $d = $utc ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $utc, new DateTimeZone('UTC')) : false;
    return $d ? $d->setTimezone(new DateTimeZone('Europe/Prague'))->format('j. n. Y H:i') : '';
}

hlavicka('Zprávy', $uzivatel, 'zpravy');
?>
<main class="w-full max-w-4xl mx-auto pt-[150px] pb-20 px-[4vw]">
<h1 class="text-4xl sm:text-6xl font-black uppercase tracking-tighter mb-10">Zprávy a oznámení</h1>
<?php if ($novych > 0): ?>
    <p class="text-sm font-bold uppercase tracking-widest text-white/60 mb-6">Nových: <?= $novych ?></p>
<?php endif; ?>

<?php if (isset($chyby['_obecna'])): ?>
    <div class="mb-6 bg-red-500/20 border border-red-500/50 text-red-200 px-5 py-4 font-bold" role="alert"><?= h($chyby['_obecna']) ?></div>
<?php endif; ?>

<details id="nova-zprava" class="bg-epilogCard border border-white/10 rounded mb-8"<?= ($chyby || $hodnoty['komu'] !== '') ? ' open' : '' ?>>
    <summary class="cursor-pointer p-4 text-sm font-bold uppercase tracking-widest">Napsat zprávu</summary>
    <form action="zpravy.php#nova-zprava" method="POST" class="p-6 pt-2" novalidate>
        <?= csrf_pole() ?>
        <input type="hidden" name="akce" value="posli">

        <div class="form-group mb-5">
            <label class="form-label" for="komu">Komu (login)</label>
            <input type="text" name="komu" id="komu" maxlength="20" required autocomplete="off" value="<?= h($hodnoty['komu']) ?>"<?= pole_atributy($chyby, 'komu', 'brutal-input') ?>>
            <?= pole_chyba($chyby, 'komu') ?>
        </div>
        <div class="form-group mb-5">
            <label class="form-label" for="predmet">Předmět</label>
            <input type="text" name="predmet" id="predmet" maxlength="<?= ZPRAVA_PREDMET_MAX ?>" required value="<?= h($hodnoty['predmet']) ?>"<?= pole_atributy($chyby, 'predmet', 'brutal-input') ?>>
            <?= pole_chyba($chyby, 'predmet') ?>
        </div>
        <div class="form-group mb-5">
            <label class="form-label" for="text">Text zprávy</label>
            <textarea name="text" id="text" rows="6" maxlength="<?= ZPRAVA_TEXT_MAX ?>" required<?= pole_atributy($chyby, 'text', 'brutal-input resize-y') ?>><?= h($hodnoty['text']) ?></textarea>
            <?= pole_chyba($chyby, 'text') ?>
        </div>
        <button type="submit" class="tl tl-primarni">Odeslat</button>
    </form>
</details>

<?php foreach ($systemove as $n): ?>
    <article class="bg-epilogCard border border-white/10 rounded p-4 mb-5 select-text<?= (int)$n['precteno'] === 0 ? ' border-l-4 !border-l-white' : '' ?>">
        <p class="font-bold"><?= h($n['obsah_notifikace']) ?><?php if ((int)$n['precteno'] === 0): ?> <span class="ml-2 bg-white text-epilogBg text-xs font-bold uppercase px-2 py-0.5">Nové</span><?php endif; ?></p>
        <p class="text-xs text-white/50 mt-1">Systémové oznámení · <?= h(cas_cs($n['cas_vytvoreni'])) ?></p>
    </article>
<?php endforeach; ?>

<?php if (!$zpravy && !$systemove): ?>
    <div class="bg-epilogCard border border-white/10 rounded p-8 text-white/50">Schránka je prázdná.</div>
<?php endif; ?>

<?php foreach ($zpravy as $z): ?>
    <article class="bg-epilogCard border border-white/10 rounded p-6 mb-5 select-text<?= (int)$z['precteno'] === 0 ? ' border-l-4 !border-l-white' : '' ?>">
        <header class="flex flex-wrap items-center gap-3">
            <h2 class="text-xl font-black uppercase break-words"><?= h($z['predmet']) ?></h2>
            <?php if ((int)$z['precteno'] === 0): ?><span class="bg-white text-epilogBg text-xs font-bold uppercase px-2 py-0.5">Nové</span><?php endif; ?>
        </header>
        <p class="text-xs text-white/50 mt-2">
            Od: <?= h($z['jmeno'] . ' ' . $z['prijmeni']) ?>
            <?php if ($z['role'] === 'admin'): ?><span class="ml-1 bg-white/10 text-white/70 font-bold uppercase px-2 py-0.5">Administrátor</span><?php endif; ?>
            · <?= h(cas_cs($z['cas_odeslani'])) ?>
        </p>
        <p class="mt-4 text-white/80 leading-relaxed break-words"><?= nl2br(h($z['text'])) ?></p>
        <div class="flex flex-wrap items-center gap-4 mt-4">
            <a class="tl text-xs !px-3 !py-1.5" href="zpravy.php?odpoved=<?= (int)$z['id'] ?>#nova-zprava">Odpovědět</a>
            <form action="zpravy.php" method="POST" class="m-0">
                <?= csrf_pole() ?>
                <input type="hidden" name="akce" value="smaz">
                <input type="hidden" name="zprava_id" value="<?= (int)$z['id'] ?>">
                <button type="submit" class="tl-odkaz tl-nebezpecne text-xs" onclick="return confirm('Smazat tuto zprávu?');">Smazat</button>
            </form>
        </div>
    </article>
<?php endforeach; ?>

<?php if ($odeslane): ?>
    <h2 class="text-2xl font-black uppercase tracking-tighter mt-14 mb-5">Odeslané</h2>
    <?php foreach ($odeslane as $o): $n = count($o['prijemci']); ?>
        <article class="bg-epilogCard border border-white/10 rounded p-6 mb-5 select-text">
            <h3 class="text-xl font-black uppercase break-words"><?= h($o['predmet']) ?></h3>
            <p class="text-xs text-white/50 mt-2">
                <?= $n > 1 ? 'Odesláno ' . $n . ' ' . sklonuj($n, 'uživateli', 'uživatelům', 'uživatelům') : 'Pro: ' . h($o['prijemci'][0]) ?>
                · <?= h(cas_cs($o['cas_odeslani'])) ?>
            </p>
            <p class="mt-4 text-white/80 leading-relaxed break-words"><?= nl2br(h($o['text'])) ?></p>
            <form action="zpravy.php" method="POST" class="mt-4">
                <?= csrf_pole() ?>
                <input type="hidden" name="akce" value="smaz_odeslane">
                <input type="hidden" name="ids" value="<?= h(implode(',', $o['ids'])) ?>">
                <button type="submit" class="tl-odkaz tl-nebezpecne text-xs" onclick="return confirm('Odebrat tuto zprávu z vašeho seznamu odeslaných?');">Smazat</button>
            </form>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
</main>
<?php
paticka();
