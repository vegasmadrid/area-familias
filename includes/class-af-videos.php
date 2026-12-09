<?php
/**
 * Vídeos de los eventos (pestaña «Vídeos» del panel de la familia).
 *
 * The events (Christmas performances, end of the year, graduations…) are managed
 * in the Área de Profesores, which reads them from the school's YouTube channel.
 * This page asks for them through its API with the e-mail of the family, so the
 * Área de Profesores marks the videos where their children appear (according to
 * the course each video was tagged with) and they are shown first.
 *
 * Every family sees every published event. The videos are "unlisted" on YouTube
 * and are played with youtube-nocookie.com. Which events the family has opened is
 * stored in its user (badge «Nuevo») and sent to the Área de Profesores (count of
 * families that opened each event).
 */

if (!defined('ABSPATH')) {
    exit;
}

class AF_Videos {

    const META_VISTOS = 'af_videos_vistos';
    const ULTIMA      = 'af_videos_ultima'; // last copy received (without the children's marks), fallback

    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('wp_ajax_af_video_visto', array($this, 'ajax_visto'));
    }

    private static function cache_key($email) {
        return 'af_vid_' . md5(strtolower($email));
    }

    /**
     * Events for a family (cached 10 minutes). If the Área de Profesores cannot be
     * reached, the last copy received is used (without the children highlighted).
     *
     * @return array { data: array|null, error: string }
     */
    public static function get_data($email, $force = false) {
        $ck = self::cache_key($email);
        if (!$force) {
            $c = get_transient($ck);
            if (is_array($c)) {
                return array('data' => $c, 'error' => '');
            }
        }
        $data = AF_Panel::api('GET', '/videos', array('email' => $email));
        if (!is_wp_error($data) && isset($data['eventos'])) {
            set_transient($ck, $data, 10 * MINUTE_IN_SECONDS);
            $copia = $data;
            foreach ($copia['eventos'] as &$e) {
                $e['tuyos'] = array();
                foreach ($e['videos'] as &$v) {
                    $v['tuyo'] = array();
                }
                unset($v);
            }
            unset($e);
            update_option(self::ULTIMA, $copia, false);
            return array('data' => $data, 'error' => '');
        }
        $ultima = get_option(self::ULTIMA);
        return array(
            'data'  => is_array($ultima) ? $ultima : null,
            'error' => is_wp_error($data) ? $data->get_error_message() : __('Respuesta inesperada del colegio.', 'area-familias'),
        );
    }

    public static function vistos($user_id) {
        $v = get_user_meta($user_id, self::META_VISTOS, true);
        return is_array($v) ? array_values(array_map('intval', $v)) : array();
    }

    public function ajax_visto() {
        check_ajax_referer('af_video_visto', 'nonce');
        $user = wp_get_current_user();
        $id = isset($_POST['evento']) ? absint($_POST['evento']) : 0;
        if (!$user->ID || !$id) {
            wp_send_json_error();
        }
        $v = self::vistos($user->ID);
        if (!in_array($id, $v, true)) {
            $v[] = $id;
            update_user_meta($user->ID, self::META_VISTOS, array_slice($v, -500));
            // Count it in the Área de Profesores (without waiting for the answer).
            $key = (string) AF_Ajustes::get('api_key');
            $base = trailingslashit((string) AF_Ajustes::get('profesores_url'));
            if ($key !== '' && $base !== '/') {
                wp_remote_post(add_query_arg('rest_route', '/area-profesores/v1/videos/visto', $base), array(
                    'timeout'  => 5,
                    'blocking' => false,
                    'headers'  => array('X-Area-Key' => $key, 'Content-Type' => 'application/json'),
                    'body'     => wp_json_encode(array('email' => $user->user_email, 'evento_id' => $id)),
                ));
            }
        }
        wp_send_json_success();
    }

    /**
     * Section of the panel.
     *
     * @return array { html, nuevos (events not opened yet), hay (bool) }
     */
    public static function render_seccion($user) {
        $r = self::get_data($user->user_email, isset($_GET['actualizar']));
        $data = $r['data'];
        $eventos = $data ? (array) $data['eventos'] : array();
        $vistos = self::vistos($user->ID);
        $dias = $data && isset($data['dias_nuevo']) ? (int) $data['dias_nuevo'] : 30;

        $nuevos = 0;
        foreach ($eventos as $e) {
            $t = strtotime((string) $e['publicado']);
            if ($dias && $t && !in_array((int) $e['id'], $vistos, true) && (current_time('timestamp') - $t) < $dias * DAY_IN_SECONDS) {
                $nuevos++;
            }
        }

        wp_enqueue_style('af-videos', AREA_FAMILIAS_URL . 'assets/css/videos.css', array(), AREA_FAMILIAS_VERSION);
        wp_enqueue_script('af-videos', AREA_FAMILIAS_URL . 'assets/js/videos-visor.js', array(), AREA_FAMILIAS_VERSION, true);
        $config = array(
            'eventos'          => $eventos,
            'aviso'            => $data ? (string) $data['aviso'] : '',
            'avisoPrimeraVez'  => true,
            'diasNuevo'        => $dias,
            'vistos'           => $vistos,
            'destacadosTitulo' => __('Las actuaciones de vuestros hijos', 'area-familias'),
            'vacio'            => __('Todavía no hay vídeos publicados. Cuando el colegio publique los de una actuación, los veréis aquí.', 'area-familias'),
            'storageKey'       => 'af-videos-aviso',
        );
        $ajax = array('url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('af_video_visto'));
        wp_add_inline_script('af-videos', '(function(){var r=document.getElementById("afp-videos-visor");if(!r||!window.VideosVisor){return;}var c=' . wp_json_encode($config) . ',a=' . wp_json_encode($ajax) . ';'
            . 'c.onVisto=function(id){var f=new FormData();f.append("action","af_video_visto");f.append("nonce",a.nonce);f.append("evento",id);fetch(a.url,{method:"POST",body:f,credentials:"same-origin"});'
            . 'var t=document.querySelector(\'.afp-tab[data-sec="videos"] .afp-n\');if(t){var n=parseInt(t.textContent,10)-1;if(n>0){t.textContent=n;}else{t.remove();}}};'
            . 'window.afVideos=new VideosVisor(r,c);})();');

        $intro = $data ? (string) $data['intro'] : '';
        $error = $r['error'];
        ob_start();
        ?>
        <div class="afp-card afp-videos">
            <h2 class="afp-h2"><?php esc_html_e('Vídeos', 'area-familias'); ?></h2>
            <?php if ($intro !== '') : ?><p class="afp-sub"><?php echo esc_html($intro); ?></p><?php endif; ?>
            <?php if ($error !== '' && $data === null) : ?>
                <div class="afp-msg error"><?php esc_html_e('Ahora mismo no se pueden cargar los vídeos. Inténtalo de nuevo en unos minutos.', 'area-familias'); ?></div>
            <?php endif; ?>
            <div id="afp-videos-visor"></div>
        </div>
        <?php
        return array('html' => ob_get_clean(), 'nuevos' => $nuevos, 'hay' => (bool) $eventos);
    }
}
