<?php
defined('ABSPATH') || exit;
trait FOA_Csv {
    // Preserve stored values. Mark potentially active spreadsheet cells as text on output only.
    private static function foa_write_row($stream, array $cells) {
        foreach ($cells as &$cell) {
            if (!is_string($cell)) continue;
            if (preg_match('/^[\x00-\x20]*[=+@-]/', $cell) ||
                preg_match('/^[\p{Z}\p{C}]*[=+@＝＋＠－-]/u', $cell) ||
                preg_match('/^[\t\r\n]/', $cell)) {
                $cell = "'" . $cell;
            }
        }
        unset($cell);
        return fputcsv($stream, $cells, ',', '"', '');
    }
}
