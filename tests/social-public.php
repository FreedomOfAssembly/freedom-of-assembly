<?php
define('ABSPATH',__DIR__);
require __DIR__.'/../main/freedomofassembly/includes/v034-workspace.php';
function get_option($key,$d){return ['brand'=>['website'=>'https://example.test','linkedin'=>'https://example.test/linkedin','facebook'=>'https://example.test/facebook','instagram'=>'javascript:alert(1)','x'=>'','youtube'=>'https://example.test/youtube']];}
function sanitize_hex_color($x){return $x;}
function esc_url($s,$p=null){return str_starts_with($s,'https://')?htmlspecialchars($s,ENT_QUOTES):'';}
function esc_attr($s){return htmlspecialchars($s,ENT_QUOTES);}
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES);}
function plugins_url($s,$p){return 'https://example.test/'.$s;}
class SocialPublic {use FreedomOfAssembly_Workspace; function foa_contrast($bg){return $bg==='#000000'?'#ffffff':'#222222';} function test($email=false){return $this->foa_social_links((object)['id'=>1,'footer_background_color'=>'#fff','email_footer_background_color'=>'#000000'],$email);}}
$s=new SocialPublic;
foreach([false,true] as $email){$html=$s->test($email);if(!str_contains($html,'>LinkedIn</span>')||!str_contains($html,'>Website</span>')||str_contains($html,'javascript:')||str_contains($html,'>Instagram</span>')||substr_count($html,'alt=""')!==4){echo "FAIL social\n";exit(1);}echo "PASS visible link labels, invalid URL rejection, ".($email?'email':'web')."\n";}
