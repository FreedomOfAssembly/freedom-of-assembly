<?php
// Focused contract checks for the shared CSV stream helpers, without WordPress.
define('ABSPATH',__DIR__);
require 'main/freedomofassembly/includes/csv.php';
class FOA_Csv_Harness {
    use FOA_Csv;
    public static function uploaded($path) { return self::foa_open_uploaded_csv($path); }
    public static function output($bom) {
        ob_start();
        $stream=self::foa_open_csv_output($bom);
        self::foa_write_row($stream,['Name','Email']);
        self::foa_write_row($stream,['=1+1','guest@example.test']);
        self::foa_close_csv($stream);
        return ob_get_clean();
    }
}
function wp_die($message){throw new RuntimeException($message);}
foreach ([null, [], __FILE__, 'php://input', ''] as $path) {
    if (false!==FOA_Csv_Harness::uploaded($path)) throw new RuntimeException('Accepted a non-upload path');
}
$plain=FOA_Csv_Harness::output(false);
$with_bom=FOA_Csv_Harness::output(true);
if ($with_bom!=="\xEF\xBB\xBF".$plain) throw new RuntimeException('BOM contract changed');
if (!str_contains($plain,"'=1+1") || !str_contains($plain,'guest@example.test')) throw new RuntimeException('CSV data contract changed');
echo "PASS CSV stream and upload checks\n";
