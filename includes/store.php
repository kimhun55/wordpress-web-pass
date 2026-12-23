<?php
defined('ABSPATH') || exit;

final class KWP_Store {
    const OPT = 'kwp_settings';
    const OPT_STYLE = 'kwp_appearance';
    const MAX_KEYS = 30;
    public static function table($name) { global $wpdb; return $wpdb->prefix . 'web_pass_' . $name; }
    public static function settings() { return wp_parse_args(get_option(self::OPT, []), ['enabled'=>0,'hours'=>24,'days'=>90]); }
    public static function enabled() { return !empty(self::settings()['enabled']); }
    public static function presets() {
        return [
            'classic' => ['name'=>'Classic Green','bg'=>'#eef4ef','bg_glow'=>'#cce6d5','card'=>'#ffffff','border'=>'#d7e5db','text'=>'#18382d','muted'=>'#67766d','accent'=>'#16764f','accent_text'=>'#ffffff','lock_bg'=>'#e6f4eb','input_bg'=>'#ffffff','input_border'=>'#cbdacf','radius'=>22,'align'=>'left'],
            'dark'    => ['name'=>'Dark Tech','bg'=>'#0b1117','bg_glow'=>'#1f3b5c','card'=>'#131b24','border'=>'#243040','text'=>'#e8eef5','muted'=>'#94a3b8','accent'=>'#0284c7','accent_text'=>'#ffffff','lock_bg'=>'#1a2b3c','input_bg'=>'#0d141c','input_border'=>'#2c3b4f','radius'=>22,'align'=>'left'],
            'blue'    => ['name'=>'Minimal Blue','bg'=>'#f1f5f9','bg_glow'=>'#dbeafe','card'=>'#ffffff','border'=>'#e2e8f0','text'=>'#0f172a','muted'=>'#64748b','accent'=>'#2563eb','accent_text'=>'#ffffff','lock_bg'=>'#eff6ff','input_bg'=>'#ffffff','input_border'=>'#cbd5e1','radius'=>18,'align'=>'center'],
            'amber'   => ['name'=>'Warm Amber','bg'=>'#faf7f2','bg_glow'=>'#fde6c4','card'=>'#ffffff','border'=>'#eadfce','text'=>'#3b2a1a','muted'=>'#7a6855','accent'=>'#b45309','accent_text'=>'#ffffff','lock_bg'=>'#fef3c7','input_bg'=>'#ffffff','input_border'=>'#d9c8b4','radius'=>20,'align'=>'left'],
        ];
    }
    public static function appearance_defaults() {
        $p = self::presets()['classic'];
        unset($p['name']);
        return array_merge([
            'preset' => 'classic',
            'brand' => '',
            'heading' => 'เข้าสู่เว็บไซต์',
            'subtitle' => 'เว็บไซต์นี้จำกัดการเข้าถึง กรุณากรอกรหัสผ่านเพื่ออ่านเนื้อหา',
            'label' => 'รหัสผ่านเว็บไซต์',
            'placeholder' => '',
            'button' => 'เข้าสู่เว็บไซต์',
            'footer' => '',
            'show_logo' => 1,
            'logo_id' => 0,
            'logo_height' => 44,
            'show_lock' => 1,
        ], $p);
    }
    public static function sanitize_hex($val, $fallback) {
        return (is_string($val) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $val)) ? strtolower($val) : $fallback;
    }
    public static function sanitize_appearance($raw) {
        $d = self::appearance_defaults();
        if (!is_array($raw)) return $d;
        $presets = self::presets();
        $out = [];
        $out['preset'] = (isset($raw['preset']) && is_string($raw['preset']) && isset($presets[$raw['preset']])) ? $raw['preset'] : 'classic';
        foreach (['brand'=>100,'heading'=>120,'label'=>100,'placeholder'=>100,'button'=>80,'footer'=>160] as $f=>$max) {
            $v = isset($raw[$f]) && is_string($raw[$f]) ? sanitize_text_field($raw[$f]) : $d[$f];
            $out[$f] = self::short($v, $max);
        }
        $sub = isset($raw['subtitle']) && is_string($raw['subtitle']) ? sanitize_textarea_field($raw['subtitle']) : $d['subtitle'];
        $out['subtitle'] = self::short($sub, 300);
        if ($out['heading']==='') $out['heading'] = $d['heading'];
        if ($out['label']==='') $out['label'] = $d['label'];
        if ($out['button']==='') $out['button'] = $d['button'];
        $out['show_logo'] = !empty($raw['show_logo']) ? 1 : 0;
        $out['logo_id'] = isset($raw['logo_id']) ? absint($raw['logo_id']) : 0;
        $lh = isset($raw['logo_height']) ? (int)$raw['logo_height'] : $d['logo_height'];
        $out['logo_height'] = max(24, min(120, $lh));
        $out['show_lock'] = !empty($raw['show_lock']) ? 1 : 0;
        foreach (['bg','bg_glow','card','border','text','muted','accent','accent_text','lock_bg','input_bg','input_border'] as $c) {
            $out[$c] = self::sanitize_hex($raw[$c] ?? '', $d[$c]);
        }
        $r = isset($raw['radius']) ? (int)$raw['radius'] : $d['radius'];
        $out['radius'] = max(0, min(36, $r));
        $out['align'] = (isset($raw['align']) && $raw['align']==='center') ? 'center' : 'left';
        return $out;
    }
    public static function appearance() {
        $saved = get_option(self::OPT_STYLE, null);
        return self::sanitize_appearance(is_array($saved) ? array_merge(self::appearance_defaults(), $saved) : self::appearance_defaults());
    }
    public static function logo_attachment_id() {
        $style = self::appearance();
        if (!empty($style['logo_id']) && wp_attachment_is_image($style['logo_id'])) return (int)$style['logo_id'];
        $custom = function_exists('get_theme_mod') ? (int)get_theme_mod('custom_logo') : 0;
        if ($custom && wp_attachment_is_image($custom)) return $custom;
        $icon = (int)get_option('site_icon');
        if ($icon && wp_attachment_is_image($icon)) return $icon;
        return 0;
    }
    public static function now() { return gmdate('Y-m-d H:i:s'); }
    public static function activate($network=false) {
        if ($network) wp_die('Activate Web Pass on each site separately.');
        self::install();
        if (get_option('kwp_schema') !== '1') wp_die('Web Pass could not create its database tables.');
        self::schedule();
    }
    public static function upgrade() {
        if (get_option('kwp_schema') !== '1') self::install();
        self::schedule();
    }
    public static function schedule() {
        if (!wp_next_scheduled('kwp_cleanup')) wp_schedule_event(time()+300,'daily','kwp_cleanup');
    }
    public static function deactivate() {
        $s=self::settings(); $s['enabled']=0; update_option(self::OPT,$s,false);
        self::revoke_all(); wp_clear_scheduled_hook('kwp_cleanup');
    }
    private static function install() {
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $c=$wpdb->get_charset_collate();
        $k=self::table('keys'); $s=self::table('sessions'); $l=self::table('logs'); $r=self::table('limits');
        dbDelta("CREATE TABLE $k (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
label varchar(191) NOT NULL,
password_hash varchar(255) NOT NULL,
enabled tinyint(1) NOT NULL DEFAULT 1,
revision bigint(20) unsigned NOT NULL DEFAULT 1,
expires_at datetime DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
last_used_at datetime DEFAULT NULL,
PRIMARY KEY  (id),
KEY enabled (enabled)
) $c;");
        dbDelta("CREATE TABLE $s (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
key_id bigint(20) unsigned NOT NULL,
key_revision bigint(20) unsigned NOT NULL,
token_hash char(64) NOT NULL,
created_at datetime NOT NULL,
expires_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY token_hash (token_hash),
KEY key_id (key_id),
KEY expires_at (expires_at)
) $c;");
        dbDelta("CREATE TABLE $l (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
event varchar(24) NOT NULL,
key_id bigint(20) unsigned DEFAULT NULL,
key_label varchar(191) NOT NULL DEFAULT '',
session_ref bigint(20) unsigned DEFAULT NULL,
post_id bigint(20) unsigned DEFAULT NULL,
post_title varchar(255) NOT NULL DEFAULT '',
device varchar(80) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY created_at (created_at),
KEY post_date (post_id,created_at),
KEY key_date (key_id,created_at),
KEY event_date (event,created_at)
) $c;");
        dbDelta("CREATE TABLE $r (
bucket char(64) NOT NULL,
attempts int(10) unsigned NOT NULL DEFAULT 0,
expires_at datetime NOT NULL,
PRIMARY KEY  (bucket),
KEY expires_at (expires_at)
) $c;");
        add_option(self::OPT,['enabled'=>0,'hours'=>24,'days'=>90],'',false);
        foreach ([$k,$s,$l,$r] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table))) !== $table) return;
        }
        update_option('kwp_schema','1',false);
    }
    public static function keys($active=false) {
        global $wpdb;
        return $wpdb->get_results('SELECT * FROM '.self::table('keys').($active?' WHERE enabled=1 AND (expires_at IS NULL OR expires_at>UTC_TIMESTAMP())':'').' ORDER BY id') ?: [];
    }
    public static function key($id) {
        global $wpdb; return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('keys').' WHERE id=%d',$id));
    }
    public static function short($s,$n) { return function_exists('mb_substr')?mb_substr($s,0,$n):preg_replace('/^(.{0,'.(int)$n.'}).*$/us','$1',$s); }
    public static function authenticate($pass) {
        if (!is_string($pass)||$pass===''||strlen($pass)>72||trim($pass)!==$pass) return null;
        foreach (self::keys(true) as $k) if (wp_check_password($pass,$k->password_hash)) return $k;
        return null;
    }
    public static function duplicate($pass,$except=0) {
        foreach (self::keys() as $k) if ((int)$k->id!==(int)$except && wp_check_password($pass,$k->password_hash)) return true;
        return false;
    }
    public static function issue($key,$token,$expires) {
        global $wpdb;
        if (!$wpdb->insert(self::table('sessions'),['key_id'=>(int)$key->id,'key_revision'=>(int)$key->revision,'token_hash'=>hash('sha256',$token),'created_at'=>self::now(),'expires_at'=>gmdate('Y-m-d H:i:s',$expires)])) return null;
        $id=$wpdb->insert_id;
        $wpdb->update(self::table('keys'),['last_used_at'=>self::now()],['id'=>$key->id]);
        return (object)['id'=>$id,'key_id'=>$key->id,'label'=>$key->label];
    }
    public static function session($token) {
        if (!is_string($token)||!preg_match('/\A[a-f0-9]{64}\z/',$token)) return null;
        global $wpdb; $s=self::table('sessions'); $k=self::table('keys');
        return $wpdb->get_row($wpdb->prepare("SELECT s.id,s.key_id,s.expires_at,k.label FROM $s s INNER JOIN $k k ON k.id=s.key_id AND k.revision=s.key_revision WHERE s.token_hash=%s AND s.expires_at>UTC_TIMESTAMP() AND k.enabled=1 AND (k.expires_at IS NULL OR k.expires_at>UTC_TIMESTAMP())",hash('sha256',$token)));
    }
    public static function revoke($id) { global $wpdb; return $wpdb->delete(self::table('sessions'),['id'=>$id],['%d']); }
    public static function revoke_all($id=0) {
        global $wpdb;
        if ($id) {
            $wpdb->query($wpdb->prepare('UPDATE '.self::table('keys').' SET revision=revision+1 WHERE id=%d',$id));
            $wpdb->delete(self::table('sessions'),['key_id'=>$id],['%d']);
        } else {
            $wpdb->query('UPDATE '.self::table('keys').' SET revision=revision+1');
            $wpdb->query('DELETE FROM '.self::table('sessions'));
        }
    }
    public static function rate_allowed($ip) {
        global $wpdb; $window=(int)floor(time()/900); $t=self::table('limits');
        foreach ([['ip:'.$ip,8],['global',150]] as $rule) {
            $bucket=hash_hmac('sha256',$rule[0].':'.$window,wp_salt('auth'));
            $ok=$wpdb->query($wpdb->prepare("INSERT INTO $t (bucket,attempts,expires_at) VALUES (%s,1,%s) ON DUPLICATE KEY UPDATE attempts=attempts+1",$bucket,gmdate('Y-m-d H:i:s',($window+2)*900)));
            if ($ok===false) return false;
            $count=$wpdb->get_var($wpdb->prepare("SELECT attempts FROM $t WHERE bucket=%s",$bucket));
            if ($count===null||(int)$count>$rule[1]) return false;
        }
        return true;
    }
    public static function log($event,$session=null,$post=0) {
        global $wpdb;
        return $wpdb->insert(self::table('logs'),['event'=>$event,'key_id'=>$session?(int)$session->key_id:null,'key_label'=>$session?$session->label:'','session_ref'=>$session?(int)$session->id:null,'post_id'=>$post?:null,'post_title'=>$post?self::short(wp_strip_all_tags(get_the_title($post)),255):'','device'=>KWP_Access::device(),'created_at'=>self::now()]);
    }
    public static function cleanup() {
        global $wpdb; $days=max(1,min(365,(int)self::settings()['days']));
        $wpdb->query($wpdb->prepare('DELETE FROM '.self::table('logs').' WHERE created_at < %s',gmdate('Y-m-d H:i:s',time()-$days*DAY_IN_SECONDS)));
        $wpdb->query('DELETE FROM '.self::table('sessions').' WHERE expires_at<=UTC_TIMESTAMP()');
        $wpdb->query('DELETE FROM '.self::table('limits').' WHERE expires_at<=UTC_TIMESTAMP()');
    }
}
