<?php
defined('ABSPATH') || exit;

final class KWP_Access {
    private static $session_checked=false;
    private static $session=null;
    public static function register() {
        add_action('init',[__CLASS__,'early'], -999);
        add_action('parse_request',[__CLASS__,'parse_guard'], -999);
        add_action('template_redirect',[__CLASS__,'guard'], -999);
        add_filter('template_include',[__CLASS__,'record_view'], PHP_INT_MAX);
        add_filter('rest_authentication_errors',[__CLASS__,'rest'], PHP_INT_MAX);
        add_filter('rest_send_nocache_headers',[__CLASS__,'rest_nocache']);
        add_action('send_headers',[__CLASS__,'protect_headers'],PHP_INT_MAX);
        add_filter('wp_sitemaps_enabled',[__CLASS__,'sitemaps']);
        add_action('wp_footer',[__CLASS__,'logout_button'],99);
        if (KWP_Store::enabled() && !defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
    }
    public static function cookie($kind='session') {
        return '__Host-kwp_'.$kind.'_'.substr(hash('sha256',home_url('/')),0,12);
    }
    private static function input($source,$name) {
        return isset($source[$name])&&is_string($source[$name])?wp_unslash($source[$name]):'';
    }
    private static function set_cookie($kind,$value,$expires) {
        if (headers_sent()||!is_ssl()) return false;
        return setcookie(self::cookie($kind),$value,['expires'=>$expires,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    }
    public static function session() {
        if (!self::$session_checked) {
            self::$session_checked=true;
            if (is_ssl()) self::$session=KWP_Store::session(self::input($_COOKIE,self::cookie()));
        }
        return self::$session;
    }
    public static function allowed() { return current_user_can('manage_options') || (bool)self::session(); }
    public static function no_cache() {
        if (headers_sent()) return;
        nocache_headers();
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0',true);
        header('X-Robots-Tag: noindex, noarchive',true);
    }
    private static function deny($code=403) {
        self::no_cache(); wp_die('ไม่สามารถเข้าถึงเนื้อหานี้ได้', 'Web Pass', ['response'=>$code]);
    }
    public static function early() {
        if (isset($_GET['kwp_logo'])) self::logo();
        if (isset($_GET['kwp_media'])) self::media();
        if (!KWP_Store::enabled()) return;
        self::no_cache();
        if (defined('XMLRPC_REQUEST')&&XMLRPC_REQUEST) self::deny();
        // Keep WP admin login/cron intact; protect public AJAX and comment endpoints.
        $pagenow=$GLOBALS['pagenow']??'';
        if ((wp_doing_ajax()||in_array($pagenow,['admin-post.php','wp-comments-post.php','wp-trackback.php'],true))&&!current_user_can('edit_posts')&&!self::allowed()) self::deny(401);
    }
    public static function rest($result) {
        if (!KWP_Store::enabled()||is_wp_error($result)) return $result;
        self::no_cache();
        // Web Pass is not a WordPress account. API integrations use WP credentials.
        if (current_user_can('edit_posts')||current_user_can('manage_options')) return $result;
        return new WP_Error('kwp_rest_forbidden','REST API requires an authorized WordPress account.',['status'=>401]);
    }
    public static function protect_headers() { if (KWP_Store::enabled()) self::no_cache(); }
    public static function rest_nocache($v) { return KWP_Store::enabled()?true:$v; }
    public static function sitemaps($v) { return KWP_Store::enabled()?false:$v; }
    public static function safe_target($uri) {
        // Accept same-origin absolute-path only. Block authority, control chars, backslash.
        if (!is_string($uri)||$uri===''||$uri[0]!=='/'||strpos($uri,'//')===0||preg_match('/[\x00-\x20\x7f\\\\]/',$uri)||preg_match('/^\/(?:%2f|%5c)/i',$uri)) return home_url('/');
        $parts=wp_parse_url($uri);
        if ($parts===false||isset($parts['host'])||isset($parts['scheme'])) return home_url('/');
        return wp_validate_redirect($uri,home_url('/'));
    }
    private static function target() { return self::safe_target(self::input($_SERVER,'REQUEST_URI')); }
    private static function finish_redirect($target) { self::no_cache(); wp_safe_redirect($target,303,'Web Pass'); exit; }
    private static function csrf() {
        $token=self::input($_COOKIE,self::cookie('csrf'));
        if (!preg_match('/\A[a-f0-9]{64}\z/',$token)) {
            $token=bin2hex(random_bytes(32));
            if (!self::set_cookie('csrf',$token,time()+1800)) return '';
        }
        return $token;
    }
    private static function valid_csrf() {
        $token=self::input($_COOKIE,self::cookie('csrf'));
        $submitted=self::input($_POST,'kwp_csrf');
        return preg_match('/\A[a-f0-9]{64}\z/',$token)&&hash_equals($token,$submitted);
    }
    public static function parse_guard($wp) {
        if (!KWP_Store::enabled()) return;
        // REST is handled separately after authentication, so application passwords continue to work.
        if (!empty($wp->query_vars['rest_route'])) return;
        if (function_exists('kimhun55_pwa_send_asset')&&in_array($wp->query_vars['kimhun55_pwa']??'', ['manifest','worker','offline'],true)) return;
        self::guard();
    }
    public static function guard() {
        if (!KWP_Store::enabled()) return;
        self::no_cache();
        // Existing Kimhun55 PWA only emits manifest, worker and static offline message.
        if (function_exists('kimhun55_pwa_send_asset')&&in_array(get_query_var('kimhun55_pwa'),['manifest','worker','offline'],true)) return;
        if (!is_ssl()) { self::deny(503); }
        $method=$_SERVER['REQUEST_METHOD']??'GET';
        $action=self::input($_POST,'kwp_action');
        if ($method==='POST'&&$action==='logout') {
            if (!self::valid_logout()) self::deny();
            $s=self::session();
            if ($s) {
                if (KWP_Store::revoke($s->id)===false) self::deny(503);
                KWP_Store::log('logout',$s);
            }
            self::set_cookie('session','',time()-3600);
            self::finish_redirect(home_url('/'));
        }
        if (self::allowed()) return;
        if ($method==='POST'&&$action==='login') {
            if (!self::valid_csrf()) self::deny();
            $ip=self::input($_SERVER,'REMOTE_ADDR');
            if (!filter_var($ip,FILTER_VALIDATE_IP)) $ip='unknown';
            if (!KWP_Store::rate_allowed($ip)) {
                header('Retry-After: 900'); self::gate('ลองใหม่ภายหลัง เนื่องจากมีการลองรหัสหลายครั้ง',429);
            }
            $key=KWP_Store::authenticate(self::input($_POST,'kwp_password'));
            if (!$key) { KWP_Store::log('login_failed'); self::gate('รหัสผ่านไม่ถูกต้องหรือหมดอายุ',401); }
            $token=bin2hex(random_bytes(32));
            $expires=time()+max(1,min(720,(int)KWP_Store::settings()['hours']))*HOUR_IN_SECONDS;
            if (!empty($key->expires_at)) $expires=min($expires,strtotime($key->expires_at.' UTC'));
            $s=KWP_Store::issue($key,$token,$expires);
            if (!$s) self::deny(503);
            if (!self::set_cookie('session',$token,$expires)) { KWP_Store::revoke($s->id); self::deny(503); }
            KWP_Store::log('login_success',$s);
            self::set_cookie('csrf','',time()-3600);
            self::finish_redirect(self::target());
        }
        if (!in_array($method,['GET','HEAD'],true)) self::deny(401);
        self::gate('',401);
    }
    private static function gate($error,$status) {
        self::no_cache();
        $csrf=self::csrf(); $target=self::target();
        if ($csrf==='') self::deny(503);
        $style=KWP_Store::appearance();
        $logo_id=!empty($style['show_logo'])?KWP_Store::logo_attachment_id():0;
        $logo_url=$logo_id?add_query_arg('kwp_logo','1',home_url('/')):'';
        $img_src=$logo_url!==''?"img-src 'self'; ":'';
        status_header($status);
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; {$img_src}style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        if (($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD') require KWP_DIR.'templates/gate.php';
        exit;
    }
    private static function logo() {
        if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) self::deny(405);
        $style=KWP_Store::appearance();
        if (empty($style['show_logo'])) self::deny(404);
        $id=KWP_Store::logo_attachment_id();
        if (!$id) self::deny(404);
        $path=get_attached_file($id);
        $uploads=wp_get_upload_dir();
        if (!is_string($path)||$path===''||!is_string($uploads['basedir']??null)) self::deny(404);
        $root=realpath($uploads['basedir']);
        $file=realpath($path);
        if ($root===false||$file===false||strpos($file,$root.DIRECTORY_SEPARATOR)!==0||!is_file($file)||!is_readable($file)) self::deny(404);
        $types=['png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp'];
        $ext=strtolower(pathinfo($file,PATHINFO_EXTENSION));
        if (!isset($types[$ext])) self::deny(403);
        header('Content-Type: '.$types[$ext]);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=3600');
        header('Content-Length: '.filesize($file));
        if (($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD') readfile($file);
        exit;
    }
    public static function record_view($template) {
        if (!KWP_Store::enabled()||!is_singular('post')||is_preview()||is_embed()||post_password_required()||($_SERVER['REQUEST_METHOD']??'')!=='GET') return $template;
        if (stripos(self::input($_SERVER,'HTTP_PURPOSE').' '.self::input($_SERVER,'HTTP_SEC_PURPOSE'),'prefetch')!==false) return $template;
        if ($s=self::session()) KWP_Store::log('view',$s,get_queried_object_id());
        return $template;
    }
    public static function logout_button() {
        if (!KWP_Store::enabled()||!self::session()) return;
        // A session-bound HMAC avoids setting a cookie after the theme has emitted headers.
        $token=self::input($_COOKIE,self::cookie());
        $csrf=hash_hmac('sha256','logout:'.$token,wp_salt('nonce'));
        echo '<form method="post" action="'.esc_url(home_url('/')).'" style="text-align:center;padding:16px"><input type="hidden" name="kwp_action" value="logout"><input type="hidden" name="kwp_logout" value="'.esc_attr($csrf).'"><button type="submit">ออกจากเว็บไซต์</button></form>';
    }
    private static function valid_logout() {
        $token=self::input($_COOKIE,self::cookie());
        return self::session() && hash_equals(hash_hmac('sha256','logout:'.$token,wp_salt('nonce')),self::input($_POST,'kwp_logout'));
    }
    public static function device() {
        $ua=self::input($_SERVER,'HTTP_USER_AGENT');
        $browser='Other';
        foreach (['Edg'=>'Edge','OPR'=>'Opera','Firefox'=>'Firefox','FxiOS'=>'Firefox','CriOS'=>'Chrome','Chrome'=>'Chrome','Safari'=>'Safari'] as $part=>$name) if (stripos($ua,$part)!==false) {$browser=$name;break;}
        $os='Other';
        foreach (['Android'=>'Android','iPhone'=>'iOS','iPad'=>'iOS','Windows'=>'Windows','Macintosh'=>'macOS','Linux'=>'Linux'] as $part=>$name) if (stripos($ua,$part)!==false) {$os=$name;break;}
        return $browser.' / '.$os;
    }
    public static function safe_media_path($base,$relative) {
        if (!is_string($relative)||$relative===''||strlen($relative)>2048||preg_match('/[\x00-\x1f\x7f\\\\]/',$relative)) return false;
        foreach (explode('/',$relative) as $part) if ($part===''||$part==='.'||$part==='..'||$part[0]==='.') return false;
        $root=realpath($base); if ($root===false) return false;
        $file=realpath($root.DIRECTORY_SEPARATOR.$relative);
        return $file!==false&&strpos($file,$root.DIRECTORY_SEPARATOR)===0&&is_file($file)&&is_readable($file)?$file:false;
    }
    private static function media() {
        self::no_cache();
        if (KWP_Store::enabled()&&(!is_ssl()||!self::allowed())) self::deny(401);
        if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) self::deny(405);
        $uploads=wp_get_upload_dir();
        // The server rewrite preserves REQUEST_URI; never use an arbitrary filename from a query parameter.
        $request_path=wp_parse_url(self::input($_SERVER,'REQUEST_URI'),PHP_URL_PATH);
        $upload_path=wp_parse_url($uploads['baseurl'],PHP_URL_PATH);
        if (!is_string($request_path)||!is_string($upload_path)) self::deny(404);
        $prefix=rtrim(rawurldecode($upload_path),'/').'/';
        $request_path=rawurldecode($request_path);
        if (strpos($request_path,$prefix)!==0) self::deny(404);
        $file=self::safe_media_path($uploads['basedir'],substr($request_path,strlen($prefix)));
        if (!$file) self::deny(404);
        $types=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp','avif'=>'image/avif','pdf'=>'application/pdf','mp4'=>'video/mp4','webm'=>'video/webm','mp3'=>'audio/mpeg','m4a'=>'audio/mp4','wav'=>'audio/wav','zip'=>'application/zip','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation'];
        $ext=strtolower(pathinfo($file,PATHINFO_EXTENSION));
        if (!isset($types[$ext])) self::deny(403);
        header('Content-Type: '.$types[$ext]);
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox; default-src \'none\'');
        header('Content-Length: '.filesize($file));
        if (strpos($types[$ext],'image/')!==0&&strpos($types[$ext],'video/')!==0&&strpos($types[$ext],'audio/')!==0) header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode(basename($file)));
        if (($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD') readfile($file);
        exit;
    }
}
