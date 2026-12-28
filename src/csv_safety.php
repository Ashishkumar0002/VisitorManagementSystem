<?php
// Formula-neutralize untrusted spreadsheet fields; fputcsv still handles CSV quoting.
function vms_csv_cell($value) {
    $value = (string)$value;
    // Spreadsheet software may trim leading Unicode whitespace/control characters,
    // interpret tab/CR/LF, and recognize full-width variants of formula prefixes.
    $leading_formula = preg_match('/\A[\p{Z}\p{C}\s]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $value);
    $leading_control = preg_match('/\A[\p{Z}\s]*[\t\r\n]/u', $value);
    if ($leading_formula === false || $leading_control === false || $leading_formula || $leading_control) {
        return "'" . $value;
    }
    return $value;
}
