<?php
declare(strict_types=1);

/**
 * Profilová fotka – pravidla a zpracování.
 *
 * Limity jsou zrcadlené v js/validace.js (konstanta FOTO) – při změně upravte oba soubory.
 * Server je ale vždy rozhodující: JS kontrola je jen pohodlí pro uživatele.
 */

const FOTO_FORMATY       = ['image/jpeg', 'image/png', 'image/gif', 'image/bmp', 'image/x-ms-bmp', 'image/tiff', 'image/webp'];
const FOTO_MAX_BAJTU     = 10 * 1024 * 1024;  // 10 MB (stejný limit musí mít PHP, viz .htaccess a .user.ini)
const FOTO_MIN_STRANA    = 200;               // každá strana min. 200 px
const FOTO_MAX_STRANA    = 5000;              // každá strana max. 5000 px
const FOTO_MAX_PIXELU    = 16000000;          // a max. 16 Mpx celkem (ochrana paměti při dekódování)
const FOTO_VYSTUP_SIRKA  = 800;               // jednotná šířka uložené fotky (800 x XXX px)
const FOTO_JPEG_KVALITA  = 90;
const FOTO_SLOZKA        = 'uploads';         // relativně ke kořeni projektu
const FOTO_OTOCENI       = [3 => 180, 6 => -90, 8 => 90];   // orientace z EXIF/TIFF => úhel pro imagerotate()

const FOTO_HLASKY = [
    'chybi'     => 'Vyberte profilovou fotku.',
    'format'    => 'Povolené formáty fotky jsou JPEG, PNG, GIF, BMP, TIFF a WebP.',
    'velikost'  => 'Fotka je příliš velká (maximum je 10 MB).',
    'male'      => 'Fotka je příliš malá (minimum je 200 × 200 px).',
    'velke'     => 'Fotka má příliš velké rozlišení (maximum je 5000 px na delší straně a 16 megapixelů).',
    'neplatna'  => 'Soubor není platný obrázek.',
    'tiff'      => 'Server teď neumí zpracovat TIFF (chybí PHP rozšíření Imagick). Použijte prosím jiný formát.',
    'upload'    => 'Nahrání fotky se nezdařilo, zkuste to prosím znovu.',
];

/**
 * Zkontroluje položku z $_FILES.
 * @return array{0: ?string, 1: ?array} [hláška chyby | null, informace o obrázku | null]
 */
function foto_zvaliduj(?array $soubor): array
{
    if ($soubor === null || ($soubor['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [FOTO_HLASKY['chybi'], null];
    }
    switch ($soubor['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return [FOTO_HLASKY['velikost'], null];
        default:
            return [FOTO_HLASKY['upload'], null];
    }

    $tmp = (string)$soubor['tmp_name'];
    if (!is_uploaded_file($tmp)) {
        return [FOTO_HLASKY['upload'], null];
    }
    if (filesize($tmp) > FOTO_MAX_BAJTU) {
        return [FOTO_HLASKY['velikost'], null];
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if (!in_array($mime, FOTO_FORMATY, true)) {
        return [FOTO_HLASKY['format'], null];
    }
    if ($mime === 'image/tiff' && !extension_loaded('imagick')) {
        error_log('foto.php: pro TIFF je potřeba PHP rozšíření Imagick.');
        return [FOTO_HLASKY['tiff'], null];
    }

    $rozmery = @getimagesize($tmp);
    if ($rozmery === false) {
        return [FOTO_HLASKY['neplatna'], null];
    }
    [$sirka, $vyska] = $rozmery;

    if ($sirka < FOTO_MIN_STRANA || $vyska < FOTO_MIN_STRANA) {
        return [FOTO_HLASKY['male'], null];
    }
    if ($sirka > FOTO_MAX_STRANA || $vyska > FOTO_MAX_STRANA || $sirka * $vyska > FOTO_MAX_PIXELU) {
        return [FOTO_HLASKY['velke'], null];
    }

    return [null, ['tmp' => $tmp, 'mime' => $mime, 'sirka' => $sirka, 'vyska' => $vyska]];
}

/**
 * Načte TIFF (GD ho neumí, proto přes Imagick) a převede ho na obrázek GD. Z vícestránkového TIFF bere první stránku.
 * @return array{0: GdImage|false, 1: int} [obrázek | false, úhel pro otočení]
 */
function foto_nacti_tiff(string $soubor): array
{
    try {
        $im = new Imagick();
        $im->readImage('tiff:' . $soubor . '[0]');   // "tiff:" = soubor se nikdy nečte jako jiný formát
        $uhel = FOTO_OTOCENI[$im->getImageOrientation()] ?? 0;
        $im->transformImageColorspace(Imagick::COLORSPACE_SRGB);   // např. CMYK z tiskových programů
        $im->setImageDepth(8);
        $im->setImageFormat('png');
        $zdroj = @imagecreatefromstring($im->getImageBlob());
        $im->clear();
        return [$zdroj, $uhel];
    } catch (ImagickException $e) {
        error_log('foto.php (TIFF): ' . $e->getMessage());
        return [false, 0];
    }
}

/**
 * Zpracuje ověřenou fotku a uloží ji do uploads/ jako JPEG (kvalita 90, rozlišení 800 x XXX px).
 * @return string cesta pro databázi relativní ke kořeni projektu, např. "uploads/3f9c….jpg"
 * @throws RuntimeException když se obrázek nepodaří zpracovat
 */
function foto_uloz(array $info): string
{
    $uhel = 0;
    if ($info['mime'] === 'image/tiff') {
        [$zdroj, $uhel] = foto_nacti_tiff($info['tmp']);
    } elseif ($info['mime'] === 'image/bmp' || $info['mime'] === 'image/x-ms-bmp') {
        $zdroj = function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($info['tmp']) : false;
    } else {
        $data = file_get_contents($info['tmp']);
        $zdroj = $data === false ? false : @imagecreatefromstring($data);
    }

    if ($zdroj === false) {
        throw new RuntimeException(FOTO_HLASKY['neplatna']);
    }

    // Otočení podle EXIF (fotky z mobilu)
    if ($info['mime'] === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($info['tmp']);
        $uhel = FOTO_OTOCENI[$exif['Orientation'] ?? 1] ?? 0;
    }
    if ($uhel !== 0 && ($otoceny = imagerotate($zdroj, $uhel, 0)) !== false) {
        $zdroj = $otoceny;
    }

    $sirka = imagesx($zdroj);
    $vyska = imagesy($zdroj);

    // Jednotné proporcionální rozlišení 800 x XXX bodů
    $novaSirka = FOTO_VYSTUP_SIRKA;
    $novaVyska = max(1, (int)round($vyska * (FOTO_VYSTUP_SIRKA / $sirka)));

    // JPEG nemá průhlednost – PNG/GIF/WebP s alfa kanálem se podkládá bílou
    $cil = imagecreatetruecolor($novaSirka, $novaVyska);
    imagefill($cil, 0, 0, imagecolorallocate($cil, 255, 255, 255));
    imagecopyresampled($cil, $zdroj, 0, 0, 0, 0, $novaSirka, $novaVyska, $sirka, $vyska);

    $slozka = dirname(__DIR__) . '/' . FOTO_SLOZKA;
    if (!is_dir($slozka) && !mkdir($slozka, 0755, true) && !is_dir($slozka)) {
        throw new RuntimeException('Nelze vytvořit složku ' . FOTO_SLOZKA . '/.');
    }

    $nazev = bin2hex(random_bytes(16)) . '.jpg';
    if (!imagejpeg($cil, $slozka . '/' . $nazev, FOTO_JPEG_KVALITA)) {
        throw new RuntimeException('Fotku se nepodařilo uložit.');
    }
    return FOTO_SLOZKA . '/' . $nazev;
}