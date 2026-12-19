<?php
defined('ABSPATH') || exit;
trait FOA_Csv {
    // A verified PHP upload and the HTTP response are stream resources, not
    // filesystem destinations. WP_Filesystem has no fgetcsv/fputcsv resource API.
    private static function foa_open_uploaded_csv($path) {
        if (!is_string($path) || !is_uploaded_file($path)) {
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Verified PHP temporary upload, read only, parsed with fgetcsv.
        return fopen($path, 'rb');
    }
    private static function foa_open_csv_output($bom=true) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- HTTP response stream, not a file on disk.
        $stream = fopen('php://output', 'wb');
        if (!$stream) {
            wp_die('CSV output could not be opened.');
        }
        if ($bom) {
            echo "\xEF\xBB\xBF";
        }
        return $stream;
    }
    private static function foa_close_csv($stream) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only the verified upload or response resource opened above.
        fclose($stream);
    }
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
