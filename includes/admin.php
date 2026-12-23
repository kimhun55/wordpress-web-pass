<?php
defined('ABSPATH') || exit;

final class KWP_Admin {
    const PAGE='web-pass';
    public static function register() {
        add_action('admin_menu',[__CLASS__,'menu']);
        add_action('admin_enqueue_scripts',[__CLASS__,'assets']);
        add_action('admin_post_kwp_manage',[__CLASS__,'manage']);
        add_action('admin_post_kwp_export',[__CLASS__,'export']);
    }
    public static function menu() {
        add_menu_page('Web Pass','Web Pass','manage_options',self::PAGE,[__CLASS__,'render'],'dashicons-shield-alt',58);
        foreach (['overview'=>'Dashboard','keys'=>'รหัสผ่าน','logs'=>'Access Logs','appearance'=>'ปรับแต่งหน้า Login','settings'=>'ตั้งค่า'] as $tab=>$label) {
            add_submenu_page(self::PAGE,$label,$label,'manage_options',self::PAGE.($tab==='overview'?'':'-'.$tab),[__CLASS__,'render']);
        }
        remove_submenu_page(self::PAGE,self::PAGE);
        add_submenu_page(self::PAGE,'Dashboard','Dashboard','manage_options',self::PAGE,[__CLASS__,'render'],0);
    }
    public static function assets($hook) {
        if (strpos($hook,'web-pass')!==false) wp_enqueue_style('kwp-admin',plugin_dir_url(KWP_FILE).'assets/admin.css',[],KWP_VERSION);
        if (strpos($hook,'web-pass-appearance')!==false) wp_enqueue_media();
    }
    private static function val($src,$key) {
        return isset($src[$key])&&is_string($src[$key])?wp_unslash($src[$key]):'';
    }
    private static function url($tab='overview',$extra=[]) {
        return add_query_arg(array_merge(['page'=>self::PAGE.($tab==='overview'?'':'-'.$tab)],$extra),admin_url('admin.php'));
    }
    private static function tab() {
        $p=self::val($_GET,'page');
        return in_array($p,['web-pass-keys','web-pass-logs','web-pass-appearance','web-pass-settings'],true)?substr($p,9):'overview';
    }
    private static function go($tab,$notice) { wp_safe_redirect(self::url($tab,['kwp_notice'=>$notice])); exit; }
    private static function form($op,$id=0) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="kwp-form"><input type="hidden" name="action" value="kwp_manage"><input type="hidden" name="op" value="'.esc_attr($op).'"><input type="hidden" name="id" value="'.esc_attr($id).'">';
        wp_nonce_field('kwp_manage');
    }
    private static function date_input($raw) {
        if ($raw==='') return null;
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw,wp_timezone());
        if (!$dt||$dt->format('Y-m-d\TH:i')!==$raw||$dt->getTimestamp()<=time()) return false;
        return gmdate('Y-m-d H:i:s',$dt->getTimestamp());
    }
    private static function key_active($k) {
        return $k && $k->enabled && (!$k->expires_at || strtotime($k->expires_at.' UTC')>time());
    }
    public static function manage() {
        if (!current_user_can('manage_options')) wp_die('Forbidden',403);
        check_admin_referer('kwp_manage');
        global $wpdb;
        $op=self::val($_POST,'op'); $id=absint(self::val($_POST,'id')); $t=KWP_Store::table('keys');
        if ($op==='settings') {
            $enabled=isset($_POST['enabled'])?1:0; $old=KWP_Store::settings();
            if ($enabled&&(!is_ssl()||!KWP_Store::keys(true)||!isset($_POST['boundary']))) self::go('settings','prerequisites');
            $hours=max(1,min(720,(int)self::val($_POST,'hours')));
            $days=max(1,min(365,(int)self::val($_POST,'days')));
            update_option(KWP_Store::OPT,['enabled'=>$enabled,'hours'=>$hours,'days'=>$days],false);
            if ($old['enabled']!=$enabled||$old['hours']!=$hours) KWP_Store::revoke_all();
            KWP_Store::cleanup();
            self::go('settings','saved');
        }
        if ($op==='revoke_all') { KWP_Store::revoke_all(); self::go('settings','revoked'); }
        if ($op==='appearance') {
            $raw=[];
            foreach (['preset','brand','heading','subtitle','label','placeholder','button','footer','logo_id','logo_height','bg','bg_glow','card','border','text','muted','accent','accent_text','lock_bg','input_bg','input_border','radius','align'] as $f) {
                $raw[$f]=self::val($_POST,$f);
            }
            $raw['show_logo']=isset($_POST['show_logo'])?1:0;
            $raw['show_lock']=isset($_POST['show_lock'])?1:0;
            update_option(KWP_Store::OPT_STYLE,KWP_Store::sanitize_appearance($raw),false);
            self::go('appearance','saved');
        }
        if ($op==='appearance_reset') {
            delete_option(KWP_Store::OPT_STYLE);
            self::go('appearance','saved');
        }
        $key=$id?KWP_Store::key($id):null;
        if ($op==='create'||$op==='edit') {
            if ($op==='edit'&&!$key) self::go('keys','missing');
            if ($op==='create'&&count(KWP_Store::keys())>=KWP_Store::MAX_KEYS) self::go('keys','limit');
            $label=KWP_Store::short(sanitize_text_field(self::val($_POST,'label')),191);
            $pass=self::val($_POST,'password'); $expires=self::date_input(self::val($_POST,'expires'));
            // WordPress hash implementations can trim surrounding whitespace; reject ambiguous input.
            if ($label===''||$expires===false||($op==='create'&&$pass==='')||($pass!==''&&(strlen($pass)<4||strlen($pass)>72||trim($pass)!==$pass||preg_match('/[\x00-\x1f\x7f]/',$pass)))) self::go('keys','invalid');
            if ($pass!==''&&KWP_Store::duplicate($pass,$id)) self::go('keys','duplicate');
            if ($op==='create') {
                $ok=$wpdb->insert($t,['label'=>$label,'password_hash'=>wp_hash_password($pass),'enabled'=>1,'expires_at'=>$expires,'created_at'=>KWP_Store::now(),'updated_at'=>KWP_Store::now()]);
            } else {
                $data=['label'=>$label,'expires_at'=>$expires,'updated_at'=>KWP_Store::now(),'revision'=>(int)$key->revision+1];
                if ($pass!=='') $data['password_hash']=wp_hash_password($pass);
                $ok=$wpdb->update($t,$data,['id'=>$id,'revision'=>$key->revision]);
                if ($ok) $wpdb->delete(KWP_Store::table('sessions'),['key_id'=>$id],['%d']);
            }
            self::go('keys',$ok?'saved':'db_error');
        }
        if (!$key) self::go('keys','missing');
        if (in_array($op,['disable','delete'],true)&&KWP_Store::enabled()&&self::key_active($key)&&count(KWP_Store::keys(true))<=1) self::go('keys','last');
        switch($op) {
            case 'disable':
            case 'enable':
                $ok=$wpdb->update($t,['enabled'=>$op==='enable'?1:0,'revision'=>(int)$key->revision+1,'updated_at'=>KWP_Store::now()],['id'=>$id,'revision'=>$key->revision]);
                if ($ok) $wpdb->delete(KWP_Store::table('sessions'),['key_id'=>$id],['%d']);
                break;
            case 'delete':
                $ok=$wpdb->delete($t,['id'=>$id],['%d']);
                if ($ok) $wpdb->delete(KWP_Store::table('sessions'),['key_id'=>$id],['%d']);
                break;
            default: self::go('keys','invalid');
        }
        self::go('keys',$ok?'saved':'db_error');
    }
    public static function local($utc) {
        return $utc ? wp_date('d/m/Y H:i',strtotime($utc.' UTC'),wp_timezone()) : '—';
    }
    public static function render() {
        if (!current_user_can('manage_options')) return;
        $tab=self::tab();
        $notices=['saved'=>'บันทึกเรียบร้อย','revoked'=>'ยกเลิกเซสชันทั้งหมดแล้ว','prerequisites'=>'ต้องใช้ HTTPS มีรหัสที่ใช้งานได้ และยืนยันการตรวจสอบ Cache/Media ก่อนเปิดป้องกัน','missing'=>'ไม่พบรหัสผ่าน','limit'=>'รองรับสูงสุด 30 รหัส','invalid'=>'ข้อมูลไม่ถูกต้อง: รหัส 4–72 ไบต์ ไม่มีช่องว่างหัวท้าย และวันหมดอายุต้องอยู่ในอนาคต','duplicate'=>'รหัสผ่านนี้ถูกใช้แล้ว','last'=>'ไม่สามารถปิดหรือลบรหัสสุดท้ายขณะเปิดการป้องกันได้','db_error'=>'ไม่สามารถบันทึกข้อมูลได้ กรุณาตรวจสอบฐานข้อมูล'];
        $n=self::val($_GET,'kwp_notice');
        echo '<div class="wrap kwp"><header class="kwp-heading"><div><h1>Web Pass</h1><p>ระบบควบคุมการเข้าถึงเว็บไซต์</p></div><span class="kwp-pill '.(KWP_Store::enabled()?'on':'off').'">'.(KWP_Store::enabled()?'Protection ON':'Protection OFF').'</span></header>';
        if (isset($notices[$n])) echo '<div class="notice '.(in_array($n,['saved','revoked'],true)?'notice-success':'notice-error').'"><p>'.esc_html($notices[$n]).'</p></div>';
        echo '<nav class="kwp-tabs">';
        foreach (['overview'=>'Dashboard','keys'=>'จัดการรหัสผ่าน','logs'=>'Access Logs','appearance'=>'ปรับแต่งหน้า Login','settings'=>'ตั้งค่า'] as $k=>$label) echo '<a class="'.($tab===$k?'active':'').'" href="'.esc_url(self::url($k)).'">'.esc_html($label).'</a>';
        echo '</nav>';
        if ($tab==='keys') self::keys(); elseif ($tab==='logs') self::logs(); elseif ($tab==='appearance') self::appearance(); elseif ($tab==='settings') self::settings(); else self::dashboard();
        echo '</div>';
    }
    private static function dashboard() {
        global $wpdb; $l=KWP_Store::table('logs');
        $today=new DateTimeImmutable('today',wp_timezone());
        $from=$today->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $until=$today->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $q=$wpdb->get_row($wpdb->prepare("SELECT SUM(event='view') views,COUNT(DISTINCT CASE WHEN event='view' THEN session_ref END) sessions,SUM(event='login_failed') failed FROM $l WHERE created_at >= %s AND created_at < %s",$from,$until));
        echo '<div class="kwp-metrics">';
        foreach (['การอ่านบทความวันนี้'=>(int)($q->views??0),'เซสชันที่อ่านวันนี้'=>(int)($q->sessions??0),'รหัสที่ใช้งาน'=>count(KWP_Store::keys(true)),'Login ไม่สำเร็จ'=>(int)($q->failed??0)] as $label=>$count) echo '<div class="kwp-card kwp-metric"><span>'.esc_html($label).'</span><strong>'.esc_html(number_format_i18n($count)).'</strong></div>';
        echo '</div><div class="kwp-columns"><section class="kwp-card"><h2>การอ่านบทความ 7 วัน</h2>';
        $counts=[];$labels=[];
        for($i=6;$i>=0;$i--) {
            $d=$today->modify("-$i days");
            $a=$d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $b=$d->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $counts[]=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $l WHERE event='view' AND created_at >= %s AND created_at < %s",$a,$b));
            $labels[]=$d->format('d/m');
        }
        $max=max(1,max($counts)); echo '<div class="kwp-chart">';
        foreach($counts as $i=>$count) echo '<div><span>'.esc_html($count).'</span><i style="height:'.esc_attr((int)round($count/$max*125)+2).'px"></i><small>'.esc_html($labels[$i]).'</small></div>';
        echo '</div></section><section class="kwp-card"><h2>บทความยอดนิยมวันนี้</h2>';
        $top=$wpdb->get_results($wpdb->prepare("SELECT post_id,MAX(post_title) title,COUNT(*) total FROM $l WHERE event='view' AND created_at >= %s AND created_at < %s GROUP BY post_id ORDER BY total DESC LIMIT 5",$from,$until));
        if (!$top) echo '<p>ยังไม่มีข้อมูล</p>';
        foreach($top as $r) echo '<div class="kwp-rank"><span>'.esc_html($r->title).'</span><strong>'.esc_html($r->total).'</strong></div>';
        echo '</section></div><section class="kwp-card"><h2>การเข้าถึงล่าสุด</h2>';
        self::rows($wpdb->get_results("SELECT * FROM $l ORDER BY id DESC LIMIT 10"));
        echo '<p><a class="button" href="'.esc_url(self::url('logs')).'">ดูทั้งหมด</a></p></section>';
    }
    private static function keys() {
        $keys=KWP_Store::keys();$edit=KWP_Store::key(absint(self::val($_GET,'edit')));
        echo '<div class="kwp-card"><h2>'.($edit?'แก้ไขรหัสผ่าน':'เพิ่มรหัสผ่าน').'</h2>';
        self::form($edit?'edit':'create',$edit?$edit->id:0);
        $expires=$edit&&$edit->expires_at?wp_date('Y-m-d\TH:i',strtotime($edit->expires_at.' UTC'),wp_timezone()):'';
        echo '<div class="kwp-fields"><label>ชื่อกำกับ<input required name="label" maxlength="191" value="'.esc_attr($edit?$edit->label:'').'"></label><label>รหัสผ่าน<input type="password" name="password" autocomplete="new-password" minlength="4" maxlength="72" '.($edit?'placeholder="เว้นว่างเพื่อใช้รหัสเดิม"':'required').'></label><label>หมดอายุ (ไม่บังคับ)<input type="datetime-local" name="expires" value="'.esc_attr($expires).'"></label></div><p class="description">รหัส 4–72 ไบต์ แนะนำสุ่มรหัสผ่านที่ยาว ไม่สามารถดูรหัสเดิมย้อนหลังได้</p><button class="button button-primary">'.($edit?'บันทึกการแก้ไข':'เพิ่มรหัสผ่าน').'</button>';
        if($edit) echo ' <a class="button" href="'.esc_url(self::url('keys')).'">ยกเลิก</a>';
        echo '</form></div><div class="kwp-card"><h2>รายการรหัสผ่าน ('.esc_html(count($keys)).'/'.KWP_Store::MAX_KEYS.')</h2><div class="kwp-scroll"><table class="widefat striped"><thead><tr><th>ชื่อกำกับ</th><th>รหัสผ่าน</th><th>สถานะ</th><th>หมดอายุ</th><th>เข้าใช้ล่าสุด</th><th>จัดการ</th></tr></thead><tbody>';
        foreach($keys as $k) {
            echo '<tr><td>'.esc_html($k->label).'</td><td>••••••••</td><td><span class="kwp-pill '.(self::key_active($k)?'on':'off').'">'.(self::key_active($k)?'ใช้งาน':'ปิด/หมดอายุ').'</span></td><td>'.esc_html(self::local($k->expires_at)).'</td><td>'.esc_html(self::local($k->last_used_at)).'</td><td class="kwp-actions"><a class="button" href="'.esc_url(self::url('keys',['edit'=>$k->id])).'">แก้ไข</a>';
            self::form($k->enabled?'disable':'enable',$k->id);echo '<button class="button">'.($k->enabled?'ปิด':'เปิด').'</button></form>';
            self::form('delete',$k->id); echo '<button class="button kwp-danger" onclick="return confirm(\'ลบรหัสนี้และยกเลิกเซสชันที่เกี่ยวข้องหรือไม่?\')">ลบ</button></form></td></tr>';
        }
        if(!$keys) echo '<tr><td colspan="6">ยังไม่มีรหัสผ่าน</td></tr>';
        echo '</tbody></table></div></div>';
    }
    private static function filters() {
        global $wpdb;
        $where=['1=1'];$args=[]; $values=[];
        $q=KWP_Store::short(sanitize_text_field(self::val($_GET,'q')),100);$values['q']=$q;
        if ($q!=='') { $like='%'.$wpdb->esc_like($q).'%';$where[]='(post_title LIKE %s OR key_label LIKE %s)';$args[]=$like;$args[]=$like; }
        $event=self::val($_GET,'event');$values['event']=$event;
        if(in_array($event,['view','login_success','login_failed','logout'],true)) {$where[]='event=%s';$args[]=$event;}
        $key=absint(self::val($_GET,'key'));$values['key']=$key;
        if($key) {$where[]='key_id=%d';$args[]=$key;}
        foreach(['from'=>' >= ','to'=>' < '] as $p=>$cmp) {
            $v=self::val($_GET,$p);$values[$p]=$v;
            if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)) {
                $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v,wp_timezone());
                if($d&&$d->format('Y-m-d')===$v) {
                    if($p==='to')$d=$d->modify('+1 day');
                    $where[]='created_at'.$cmp.'%s';$args[]=$d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                }
            }
        }
        return [implode(' AND ',$where),$args,$values];
    }
    private static function query($sql,$args) { global $wpdb; return $args?$wpdb->prepare($sql,$args):$sql; }
    private static function rows($rows) {
        $labels=['view'=>'อ่านบทความ','login_success'=>'Login สำเร็จ','login_failed'=>'Login ไม่สำเร็จ','logout'=>'Logout'];
        echo '<div class="kwp-scroll"><table class="widefat striped"><thead><tr><th>เวลา</th><th>เหตุการณ์</th><th>บทความ</th><th>ชื่อรหัส</th><th>อุปกรณ์</th><th>Session</th></tr></thead><tbody>';
        foreach($rows?:[] as $r) echo '<tr><td>'.esc_html(self::local($r->created_at)).'</td><td>'.esc_html($labels[$r->event]??$r->event).'</td><td>'.esc_html($r->post_title?:'—').($r->post_id?' <small>#'.esc_html($r->post_id).'</small>':'').'</td><td>'.esc_html($r->key_label?:'—').'</td><td>'.esc_html($r->device).'</td><td>'.esc_html($r->session_ref?:'—').'</td></tr>';
        if(!$rows) echo '<tr><td colspan="6">ไม่มีข้อมูล</td></tr>';
        echo '</tbody></table></div>';
    }
    private static function logs() {
        global $wpdb; [$where,$args,$v]=self::filters();$t=KWP_Store::table('logs');
        $total=(int)$wpdb->get_var(self::query("SELECT COUNT(*) FROM $t WHERE $where",$args));
        $pages=max(1,(int)ceil($total/30));$p=max(1,min($pages,absint(self::val($_GET,'pnum'))));$offset=($p-1)*30;
        $rows=$wpdb->get_results(self::query("SELECT * FROM $t WHERE $where ORDER BY id DESC LIMIT 30 OFFSET %d",array_merge($args,[$offset])));
        echo '<div class="kwp-card"><h2>Access Logs</h2><form method="get" class="kwp-filter"><input type="hidden" name="page" value="web-pass-logs"><label>ค้นหา<input name="q" value="'.esc_attr($v['q']).'" placeholder="บทความ / ชื่อรหัส"></label><label>เหตุการณ์<select name="event"><option value="">ทั้งหมด</option>';
        foreach(['view'=>'อ่านบทความ','login_success'=>'Login สำเร็จ','login_failed'=>'Login ไม่สำเร็จ','logout'=>'Logout'] as $k=>$label) echo '<option value="'.esc_attr($k).'" '.selected($v['event'],$k,false).'>'.esc_html($label).'</option>';
        echo '</select></label><label>รหัส<select name="key"><option value="0">ทั้งหมด</option>';
        foreach(KWP_Store::keys() as $k) echo '<option value="'.esc_attr($k->id).'" '.selected($v['key'],$k->id,false).'>'.esc_html($k->label).'</option>';
        echo '</select></label><label>ตั้งแต่<input type="date" name="from" value="'.esc_attr($v['from']).'"></label><label>ถึง<input type="date" name="to" value="'.esc_attr($v['to']).'"></label><button class="button button-primary">ค้นหา</button><a class="button" href="'.esc_url(self::url('logs')).'">ล้างตัวกรอง</a></form>';
        $export=wp_nonce_url(add_query_arg(array_merge($v,['action'=>'kwp_export']),admin_url('admin-post.php')),'kwp_export');
        echo '<p>'.esc_html(number_format_i18n($total)).' รายการ · <a class="button" href="'.esc_url($export).'">Export CSV</a></p>';
        self::rows($rows);
        echo '<div class="kwp-pagination">';
        if($p>1) echo '<a class="button" href="'.esc_url(self::url('logs',array_merge($v,['pnum'=>$p-1]))).'">ก่อนหน้า</a> ';
        echo 'หน้า '.esc_html($p).' / '.esc_html($pages).' ';
        if($p<$pages) echo '<a class="button" href="'.esc_url(self::url('logs',array_merge($v,['pnum'=>$p+1]))).'">ถัดไป</a>';
        echo '</div></div>';
    }
    public static function csv_cell($v) {
        $v=(string)$v;
        return preg_match('/^[\s\x00-\x1f]*[=+@-]|^[\t\r\n]/u',$v)?"'".$v:$v;
    }
    public static function export() {
        if(!current_user_can('manage_options')) wp_die('Forbidden',403);
        check_admin_referer('kwp_export');
        global $wpdb; [$where,$args]=self::filters();$t=KWP_Store::table('logs');
        KWP_Access::no_cache(); header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="web-pass-logs.csv"');
        $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
        fputcsv($out,['UTC time','Event','Post ID','Post title','Key ID','Key label','Session ID','Device'],',','"','');
        $last=(int)$wpdb->get_var("SELECT MAX(id) FROM $t")+1;
        while($last>1) {
            $rows=$wpdb->get_results(self::query("SELECT * FROM $t WHERE ($where) AND id < %d ORDER BY id DESC LIMIT 500",array_merge($args,[$last])));
            if(!$rows)break;
            foreach($rows as $r) {
                fputcsv($out,array_map([__CLASS__,'csv_cell'],[$r->created_at,$r->event,$r->post_id,$r->post_title,$r->key_id,$r->key_label,$r->session_ref,$r->device]),',','"','');
                $last=(int)$r->id;
            }
            if(connection_aborted())break;
        }
        fclose($out);exit;
    }
    private static function appearance() {
        $s = KWP_Store::appearance();
        $presets = KWP_Store::presets();
        $site_name = get_bloginfo('name');
        $effective_logo_id = KWP_Store::logo_attachment_id();
        $effective_logo_url = $effective_logo_id ? add_query_arg('kwp_logo','1',home_url('/')) : '';
        $colors = [
            'bg'=>'พื้นหลัง', 'bg_glow'=>'แสงพื้นหลัง', 'card'=>'การ์ด', 'border'=>'เส้นขอบการ์ด',
            'text'=>'ตัวอักษรหลัก', 'muted'=>'ตัวอักษรรอง', 'accent'=>'สีหลัก / ปุ่ม', 'accent_text'=>'ตัวอักษรปุ่ม',
            'lock_bg'=>'พื้นหลังไอคอน', 'input_bg'=>'พื้นหลังช่องกรอก', 'input_border'=>'ขอบช่องกรอก'
        ];
        echo '<div class="kwp-customizer"><div class="kwp-card">';
        echo '<h2>ธีมสำเร็จรูป (Presets)</h2><div class="kwp-presets" id="kwp-presets">';
        foreach ($presets as $pk => $p) {
            echo '<button type="button" class="kwp-preset'.($s['preset']===$pk?' sel':'').'" data-preset="'.esc_attr($pk).'"><span class="kwp-sw" style="background:'.esc_attr($p['accent']).'"></span>'.esc_html($p['name']).'</button>';
        }
        echo '</div>';
        self::form('appearance');
        echo '<input type="hidden" name="preset" id="kwp-preset-val" value="'.esc_attr($s['preset']).'">';
        echo '<input type="hidden" name="logo_id" id="kwp-logo-id" value="'.esc_attr($s['logo_id']).'">';
        echo '<h2>ข้อความและโลโก้</h2>';
        echo '<div class="kwp-fields-2">';
        echo '<label>ชื่อแบรนด์ / เว็บ<input name="brand" id="kwp-brand" maxlength="100" value="'.esc_attr($s['brand']).'" placeholder="'.esc_attr($site_name).'"></label>';
        echo '<label>หัวข้อหลัก<input name="heading" id="kwp-heading" maxlength="120" value="'.esc_attr($s['heading']).'" required></label>';
        echo '</div>';
        echo '<label class="kwp-full">ข้อความอธิบาย<textarea name="subtitle" id="kwp-subtitle" rows="2" maxlength="300">'.esc_textarea($s['subtitle']).'</textarea></label>';
        echo '<div class="kwp-fields-2">';
        echo '<label>ป้ายกำกับช่องรหัส<input name="label" id="kwp-label" maxlength="100" value="'.esc_attr($s['label']).'" required></label>';
        echo '<label>Placeholder ช่องรหัส<input name="placeholder" id="kwp-placeholder" maxlength="100" value="'.esc_attr($s['placeholder']).'"></label>';
        echo '<label>ข้อความปุ่ม<input name="button" id="kwp-button" maxlength="80" value="'.esc_attr($s['button']).'" required></label>';
        echo '<label>ข้อความด้านล่าง (Footer)<input name="footer" id="kwp-footer" maxlength="160" value="'.esc_attr($s['footer']).'" placeholder="© '.esc_attr($site_name).'"></label>';
        echo '</div>';
        echo '<div class="kwp-logo-row">';
        echo '<label class="kwp-inline"><input type="checkbox" name="show_logo" id="kwp-show-logo" value="1" '.checked($s['show_logo'],1,false).'> แสดงโลโก้เว็บไซต์ (ดึง Site Logo อัตโนมัติหากไม่ได้เลือกเอง)</label>';
        echo '<div class="kwp-logo-btns"><button type="button" class="button" id="kwp-pick-logo">เลือกรูปโลโก้</button> <button type="button" class="button" id="kwp-clear-logo">ใช้โลโก้เว็บเดิม</button> <label class="kwp-inline">สูง <input type="number" name="logo_height" id="kwp-logo-height" min="24" max="120" value="'.esc_attr($s['logo_height']).'"> px</label></div>';
        echo '</div>';
        echo '<h2>สีและรูปแบบ</h2><div class="kwp-colors">';
        foreach ($colors as $ck => $clabel) {
            echo '<label class="kwp-color"><input type="color" name="'.esc_attr($ck).'" id="kwp-c-'.esc_attr($ck).'" value="'.esc_attr($s[$ck]).'"><span>'.esc_html($clabel).'</span></label>';
        }
        echo '</div>';
        echo '<div class="kwp-fields-2">';
        echo '<label>ความโค้งมุมการ์ด (px)<input type="number" name="radius" id="kwp-radius" min="0" max="36" value="'.esc_attr($s['radius']).'"></label>';
        echo '<label>การจัดวาง<select name="align" id="kwp-align"><option value="left" '.selected($s['align'],'left',false).'>ชิดซ้าย</option><option value="center" '.selected($s['align'],'center',false).'>กึ่งกลาง</option></select></label>';
        echo '</div>';
        echo '<label class="kwp-inline" style="margin:12px 0"><input type="checkbox" name="show_lock" id="kwp-show-lock" value="1" '.checked($s['show_lock'],1,false).'> แสดงไอคอนแม่กุญแจ</label>';
        echo '<div class="kwp-actions"><button class="button button-primary">บันทึกหน้า Login</button></div>';
        echo '</form>';
        echo '<div style="margin-top:10px">';
        self::form('appearance_reset');
        echo '<button class="button" onclick="return confirm(\'รีเซ็ตหน้า Login กลับเป็นค่าเริ่มต้นหรือไม่?\')">รีเซ็ตเป็นค่าเริ่มต้น</button></form></div>';
        echo '</div>';

        // Right column: Live Preview
        echo '<div class="kwp-card kwp-preview-shell"><div class="kwp-preview-wrap" id="kwp-pv-wrap">';
        echo '<span class="kwp-pv-badge">Live Preview</span>';
        echo '<div class="kwp-pv-card" id="kwp-pv-card">';
        echo '<div class="kwp-pv-brand" id="kwp-pv-brand"></div>';
        echo '<div class="kwp-pv-lock" id="kwp-pv-lock"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 118 0v3m-4 4v3"/></svg></div>';
        echo '<h3 id="kwp-pv-heading"></h3><p id="kwp-pv-subtitle"></p>';
        echo '<label id="kwp-pv-label"></label><input type="password" id="kwp-pv-input" value="••••••" readonly tabindex="-1">';
        echo '<button type="button" id="kwp-pv-btn"></button><div class="kwp-pv-foot" id="kwp-pv-foot"></div>';
        echo '</div></div></div></div>';

        $js_presets = wp_json_encode($presets);
        $js_site = wp_json_encode($site_name);
        $js_logo = wp_json_encode($effective_logo_url);
        echo "<script>(function(){
const presets=$js_presets, siteName=$js_site;
let logoUrl=$js_logo, defaultLogoUrl=$js_logo;
const $=id=>document.getElementById(id);
const ckeys=".wp_json_encode(array_keys($colors)).";
function sync(){
  const wrap=$('kwp-pv-wrap'), card=$('kwp-pv-card'), brandEl=$('kwp-pv-brand');
  const v=id=>$(id).value;
  const g=k=>$('kwp-c-'+k).value;
  wrap.style.background='radial-gradient(ellipse at bottom left,'+g('bg_glow')+',transparent 60%),'+g('bg');
  card.style.background=g('card');
  card.style.borderColor=g('border');
  card.style.color=g('text');
  card.style.borderRadius=Math.max(0,Math.min(36,parseInt(v('kwp-radius')||22,10)))+'px';
  const center=v('kwp-align')==='center';
  card.style.textAlign=center?'center':'left';
  brandEl.style.justifyContent=center?'center':'flex-start';
  const brand=v('kwp-brand').trim()||siteName;
  brandEl.innerHTML='';
  if($('kwp-show-logo').checked && logoUrl){
    const img=document.createElement('img');
    img.src=logoUrl; img.alt=brand;
    img.style.maxHeight=Math.max(24,Math.min(120,parseInt(v('kwp-logo-height')||44,10)))+'px';
    brandEl.appendChild(img);
  } else {
    brandEl.textContent=brand;
  }
  const lock=$('kwp-pv-lock');
  lock.style.display=$('kwp-show-lock').checked?'inline-grid':'none';
  lock.style.background=g('lock_bg');
  lock.style.color=g('accent');
  $('kwp-pv-heading').textContent=v('kwp-heading')||'เข้าสู่เว็บไซต์';
  $('kwp-pv-heading').style.color=g('text');
  $('kwp-pv-subtitle').textContent=v('kwp-subtitle');
  $('kwp-pv-subtitle').style.color=g('muted');
  $('kwp-pv-label').textContent=v('kwp-label')||'รหัสผ่านเว็บไซต์';
  $('kwp-pv-label').style.color=g('text');
  const inp=$('kwp-pv-input');
  inp.style.background=g('input_bg');
  inp.style.borderColor=g('input_border');
  inp.style.color=g('text');
  inp.style.textAlign=center?'center':'left';
  inp.placeholder=v('kwp-placeholder');
  const btn=$('kwp-pv-btn');
  btn.textContent=v('kwp-button')||'เข้าสู่เว็บไซต์';
  btn.style.background=g('accent');
  btn.style.color=g('accent_text');
  $('kwp-pv-foot').textContent=v('kwp-footer').trim()||('© '+siteName);
  $('kwp-pv-foot').style.color=g('muted');
}
document.querySelectorAll('#kwp-presets .kwp-preset').forEach(b=>{
  b.addEventListener('click',()=>{
    const k=b.dataset.preset, p=presets[k]; if(!p)return;
    document.querySelectorAll('#kwp-presets .kwp-preset').forEach(x=>x.classList.remove('sel'));
    b.classList.add('sel');
    $('kwp-preset-val').value=k;
    ckeys.forEach(c=>{if(p[c])$('kwp-c-'+c).value=p[c];});
    $('kwp-radius').value=p.radius;
    $('kwp-align').value=p.align;
    sync();
  });
});
document.querySelectorAll('.kwp-customizer input,.kwp-customizer textarea,.kwp-customizer select').forEach(el=>{
  el.addEventListener('input',sync); el.addEventListener('change',sync);
});
if(window.wp && wp.media){
  $('kwp-pick-logo').addEventListener('click',()=>{
    const frame=wp.media({title:'เลือกรูปโลโก้',button:{text:'ใช้รูปนี้'},library:{type:'image'},multiple:false});
    frame.on('select',()=>{
      const att=frame.state().get('selection').first().toJSON();
      $('kwp-logo-id').value=att.id;
      logoUrl=att.url;
      $('kwp-show-logo').checked=true;
      sync();
    });
    frame.open();
  });
}
$('kwp-clear-logo').addEventListener('click',()=>{
  $('kwp-logo-id').value='0';
  logoUrl=defaultLogoUrl;
  sync();
});
sync();
})();</script>";
    }
    private static function settings() {
        $s=KWP_Store::settings();
        echo '<div class="kwp-card"><h2>ตั้งค่าการป้องกัน</h2><p class="kwp-warning"><strong>ก่อนเปิด:</strong> ปิด full-page cache/CDN cache, ป้องกัน direct uploads และทดสอบ PWA/API ตาม README บน staging ก่อน หากไม่ทำ เนื้อหาอาจเข้าถึงได้โดยตรงโดยไม่ผ่าน WordPress</p>';
        self::form('settings');
        echo '<div class="kwp-settings"><label><input type="checkbox" name="enabled" '.checked($s['enabled'],1,false).'> เปิดระบบป้องกันหน้าเว็บไซต์</label><label>อายุ Login (ชั่วโมง)<input type="number" name="hours" min="1" max="720" required value="'.esc_attr($s['hours']).'"></label><label>อายุ Log (วัน)<input type="number" name="days" min="1" max="365" required value="'.esc_attr($s['days']).'"></label><label><input type="checkbox" name="boundary"> ยืนยันตรวจสอบ HTTPS, Cache/CDN, PWA และ Media ตามคู่มือแล้ว (ต้องเลือกเมื่อบันทึกสถานะเปิด)</label></div><p class="description">ผู้ดูแล WordPress ไม่ต้อง Login ซ้ำ · REST API ใช้บัญชี WordPress ที่มีสิทธิ์แก้ไขบทความ · เปลี่ยนอายุเซสชันหรือเปิด/ปิดการป้องกันจะยกเลิกเซสชันเดิม</p><button class="button button-primary">บันทึกการตั้งค่า</button></form></div><div class="kwp-card"><h2>จัดการเซสชัน</h2><p>บังคับให้ผู้ใช้ Web Pass ทั้งหมดกรอกรหัสผ่านใหม่</p>';
        self::form('revoke_all');echo '<button class="button kwp-danger" onclick="return confirm(\'ยกเลิกเซสชันทั้งหมด?\')">ยกเลิกเซสชันทั้งหมด</button></form></div>';
    }
}
