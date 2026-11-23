<?php
declare(strict_types=1);

/**
 * Náhrada za funkce z rozšíření mbstring, které na některých instalacích PHP (např. na Windows)
 * nemusí být zapnuté (php.ini: extension=mbstring). Bez ní by stránka skončila "Call to undefined function mb_strlen()".
 * Když je mbstring k dispozici, použije se původní funkce a tento soubor nic nedělá.
 */

if (!function_exists('mb_strlen')) {
    /** Počet znaků (ne bajtů) v UTF-8 řetězci. */
    function mb_strlen(string $retezec, ?string $kodovani = null): int
    {
        if (function_exists('iconv_strlen')) {
            $n = @iconv_strlen($retezec, 'UTF-8');
            if ($n !== false) {
                return $n;
            }
        }
        $n = preg_match_all('/./su', $retezec);
        return $n === false ? strlen($retezec) : $n;   // neplatné UTF-8 -> aspoň počet bajtů
    }
}
