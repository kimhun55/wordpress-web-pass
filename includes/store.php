<?php
defined('ABSPATH') || exit;

final class KWP_Store {
    const OPT = 'kwp_settings';
    const MAX_KEYS = 30;
    public static function table($name) { global $wpdb; return $wpdb->prefix . 'web_pass_' . $name; }
    public static function settings() { return wp_parse_args(get_option(self::OPT, []), ['enabled'=>0,'hours'=>24,'days'=>90]); }
    public static function enabled() { return !empty(self::settings()['enabled']); }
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
