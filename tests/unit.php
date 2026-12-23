<?php
// Standalone tests: only pure input validation and default-setting behavior. No live WP or database.
define('ABSPATH',__DIR__);
function home_url($p='/'){return 'https://example.test'.$p;}
function wp_parse_url($u,$component=-1){return parse_url($u,$component);}
function wp_validate_redirect($u,$fallback){return $u;}
function get_option($k,$default=[]){return $default;}
function wp_parse_args($a,$b){return array_merge($b,$a);}
function sanitize_text_field($s){return trim(strip_tags((string)$s));}
function sanitize_textarea_field($s){return trim(strip_tags((string)$s));}
function absint($v){return abs((int)$v);}
require __DIR__.'/../includes/store.php';
require __DIR__.'/../includes/access.php';
require __DIR__.'/../includes/admin.php';
$n=0;
function check($value,$message){global $n;$n++;if(!$value){fwrite(STDERR,"FAIL: $message\n");exit(1);}echo "PASS: $message\n";}
$default=KWP_Store::settings();
check($default===['enabled'=>0,'hours'=>24,'days'=>90],'safe activation, 24h session, 90d retention');
foreach(['/','/article/example?foo=bar','/ข่าว'] as $safe) check(KWP_Access::safe_target($safe)===$safe,'local redirect '.$safe);
foreach(['https://evil.test','//evil.test','/\\evil.test','/%2fevil.test','/%5cevil.test',"/\r\nLocation: //evil.test",''] as $bad) check(KWP_Access::safe_target($bad)==='https://example.test/','reject external or malformed redirect '.json_encode($bad));
$base=sys_get_temp_dir().'/kwp-test-'.bin2hex(random_bytes(5));
mkdir($base);mkdir($base.'/2026');file_put_contents($base.'/2026/test.jpg','hello');file_put_contents($base.'/2026/test 2.png','hello');
$outside=$base.'-outside';file_put_contents($outside,'private');symlink($outside,$base.'/2026/link.jpg');
check(KWP_Access::safe_media_path($base,'2026/test.jpg')===realpath($base.'/2026/test.jpg'),'allowed media file');
check(KWP_Access::safe_media_path($base,'2026/test 2.png')===realpath($base.'/2026/test 2.png'),'filenames with spaces');
foreach(['../'.basename($outside),'2026/../2026/test.jpg','2026/link.jpg','/2026/test.jpg','2026/.env','2026//test.jpg','2026\\test.jpg',"2026/test.jpg\0"] as $bad)check(KWP_Access::safe_media_path($base,$bad)===false,'reject unsafe media '.json_encode($bad));
unlink($base.'/2026/link.jpg');unlink($base.'/2026/test.jpg');unlink($base.'/2026/test 2.png');unlink($outside);rmdir($base.'/2026');rmdir($base);
foreach(['=HYPERLINK("x")','+1','-1','@SUM(1)','  =1',"\tfoo","\rfoo"] as $v) check(KWP_Admin::csv_cell($v)==="'".$v,'neutralize CSV formula '.json_encode($v));
check(KWP_Admin::csv_cell('WordPress Security')==='WordPress Security','ordinary CSV text unchanged');
check(KWP_Store::session('bad')===null,'reject malformed session token before lookup');
check(strpos(KWP_Access::cookie(),'__Host-kwp_session_')===0,'host-only cookie prefix');
$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0 (iPhone) CriOS/123 Safari/604';function wp_unslash($s){return stripslashes($s);}
check(KWP_Access::device()==='Chrome / iOS','coarse browser and OS summary');
check(KWP_Store::sanitize_hex('#16764F','#000000')==='#16764f','accept valid 6-digit hex');
foreach(['red','#fff','#123456;color:red','javascript:alert(1)',''] as $bad) check(KWP_Store::sanitize_hex($bad,'#123456')==='#123456','reject unsafe color '.json_encode($bad));
$san=KWP_Store::sanitize_appearance(['preset'=>'nope','bg'=>'#fff;background:red','radius'=>999,'logo_height'=>5,'align'=>'right','heading'=>'<b>Hi</b>','show_logo'=>1]);
check($san['preset']==='classic','fallback invalid preset');
check($san['bg']==='#eef4ef','fallback invalid bg color');
check($san['radius']===36,'clamp max border radius');
check($san['logo_height']===24,'clamp min logo height');
check($san['align']==='left','fallback invalid alignment');
check($san['heading']==='Hi','strip HTML tags from heading');
echo "$n tests passed.\n";
