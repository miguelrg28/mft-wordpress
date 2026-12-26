<?php
/**
 * Plugin Name: MFT Scripts de la página de pago
 * Description: PCI DSS 6.4.3. En el checkout y en "pagar orden" (donde se escribe la tarjeta) solo corren scripts servidos desde www.masflowteam.net y los scripts en línea que imprime el propio sitio.
 *
 * Qué hace, solo en esas páginas (la de orden recibida no cuenta):
 * 1. Quita los scripts que no hacen falta para pagar (publicidad, estadísticas,
 *    notificaciones, calendario, Meta Pixel). En el resto del sitio siguen igual.
 * 2. Envía una Content-Security-Policy `script-src 'self' 'nonce-…'`:
 *    - ningún script de otro dominio se ejecuta;
 *    - los scripts en línea solo corren si llevan el nonce de esa petición. El
 *      filtro de salida se lo pone a los que imprime el servidor; uno que se
 *      inyecte después en el navegador (XSS, extensión, script comprometido) o
 *      un atributo onclick="…" no lo tiene y el navegador lo bloquea.
 *    3D Secure no se afecta: el MethodForm va a un iframe y el challenge es un
 *    POST a otra página, y script-src no restringe ninguno de los dos.
 *
 * Inventario y justificación de cada script autorizado:
 * PCI-AZUL-MasFlowTeam/Inventario-scripts-pago-6.4.3.md. Para autorizar un
 * script nuevo en el checkout hay que agregarlo a ese inventario primero.
 */

defined('ABSPATH') || exit;

function mft_is_card_page(): bool
{
    return function_exists('is_checkout') && is_checkout()
        && !(function_exists('is_order_received_page') && is_order_received_page());
}

/** Handles que no se cargan en la página de pago. */
function mft_card_page_blocked_handles(): array
{
    return [
        'fooevents-calendar-moment',             // calendario de eventos: no se usa al pagar
        'fooevents-calendar-full-callendar',
        'fooevents-calendar-full-callendar-locale',
        'wootrello',                             // integración con Trello: trabaja en el servidor
        'woocommerce-analytics',                 // Jetpack: stats.wp.com
        'woocommerce-analytics-client',
        'mailchimp-woocommerce-pixel-tracking',  // pixel de Mailchimp
        'mailchimp-woocommerce-pixel-tracking-blocks',
    ];
}

$mft_dequeue = function () {
    if (!mft_is_card_page()) {
        return;
    }
    foreach (mft_card_page_blocked_handles() as $handle) {
        wp_dequeue_script($handle);
    }
};
add_action('wp_enqueue_scripts', $mft_dequeue, 9999);
add_action('wp_print_scripts', $mft_dequeue, 1);
add_action('wp_print_footer_scripts', $mft_dequeue, 1);

/**
 * Lo que los plugins imprimen a mano (sin handle): AdSense del tema, WonderPush
 * y el script de sitio conectado de Mailchimp (mcjs). Se quitan del HTML de la
 * página de pago. La CSP de abajo los bloquearía igual; quitarlos
 * evita errores en la consola y deja el inventario limpio.
 *
 * Va en `wp` y no en `template_redirect` porque la Plataforma MFT dibuja el
 * checkout en template_redirect con prioridad 0 y termina ahí la petición.
 * El filtro de salida también quita por su id (`<handle>-js`) los scripts de la
 * lista de arriba, por si algún plugin los imprime sin pasar por la cola.
 */
add_action('wp', function () {
    if (!mft_is_card_page() || is_admin() || wp_doing_ajax()) {
        return;
    }

    // Nonce nuevo en cada petición (la página de pago no se guarda en caché).
    $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }

    if (!headers_sent()) {
        header("Content-Security-Policy: script-src 'self' 'nonce-{$nonce}'; object-src 'none'; base-uri 'self'");
    }

    ob_start(function (string $html) use ($nonce): string {
        $own = preg_quote((string) wp_parse_url(home_url(), PHP_URL_HOST), '#');

        // <script src="..."> de otro dominio.
        $html = preg_replace(
            '#<script\b[^>]*\bsrc=["\'](?:https?:)?//(?!' . $own . '[/"\'])[^"\']*["\'][^>]*>\s*</script>\s*#i',
            '',
            $html
        ) ?? $html;

        // Scripts de la lista de bloqueados, por su id, y sus variables (-js-extra/-before/-after).
        $ids = implode('|', array_map(fn($h) => preg_quote($h, '#'), mft_card_page_blocked_handles()));
        $html = preg_replace('#<script\b[^>]*\bid=["\'](?:' . $ids . ')-js(?:-extra|-before|-after)?["\'][^>]*>.*?</script>\s*#is', '', $html) ?? $html;

        // Scripts en línea que cargan código de terceros.
        $html = preg_replace_callback('#<script\b(?![^>]*\bsrc=)[^>]*>.*?</script>\s*#is', function ($m) {
            return preg_match('#WonderPush|chimpstatic\.com|adsbygoogle|googletagmanager\.com|stats\.wp\.com|connect\.facebook\.net|fbevents\.js|\bfbq\(#i', $m[0])
                ? '' : $m[0];
        }, $html) ?? $html;

        // Nonce en cada <script> que imprimió el servidor (los que quedan tras la limpieza).
        $html = preg_replace('#<script\b(?![^>]*\bnonce=)#i', '<script nonce="' . $nonce . '"', $html) ?? $html;

        return $html;
    });
});
