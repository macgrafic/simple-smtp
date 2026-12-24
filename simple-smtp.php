<?php
/**
 * Plugin Name: Simple SMTP
 * Description: Envía todos los correos de WordPress (WooCommerce, formularios de Bricks, avisos…) a través de un servidor SMTP. Configurable desde Ajustes → Simple SMTP o con constantes en wp-config.php.
 * Version: 1.1.1
 * Update URI: https://github.com/macgrafic/simple-smtp/
 * Author: Paco Castilla
 * Author URI: https://macgrafic.com
 * License: GPL2
 * Requires at least: 5.8
 * Requires PHP: 8.4
 */

if (!defined('ABSPATH')) exit;

// ─── Actualizaciones automáticas desde GitHub ─────────────────────────────
// Solo donde puede hacer falta (administración, cron y WP-CLI): así no se carga en cada visita a la web.
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;
if (is_admin() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
	require_once plugin_dir_path(__FILE__) . 'plugin-update-checker/load-v5p5.php';
	PucFactory::buildUpdateChecker(
		'https://github.com/macgrafic/simple-smtp/',
		__FILE__,
		'simple-smtp'
	);
}
// ──────────────────────────────────────────────────────────────────────────

class Simple_SMTP {

	const OPTION     = 'simple_smtp_settings';
	const ERRORS     = 'simple_smtp_errors';
	const PAGE       = 'simple-smtp';
	const MAX_ERRORS = 20;
	const ERROR_DAYS = 30;

	/**
	 * Campos configurables => [constante de wp-config.php, valor por defecto].
	 */
	private $fields = array(
		'enabled'    => array('SIMPLE_SMTP_ENABLED', 1),
		'host'       => array('SIMPLE_SMTP_HOST', ''),
		'port'       => array('SIMPLE_SMTP_PORT', 587),
		'encryption' => array('SIMPLE_SMTP_ENCRYPTION', 'tls'),
		'auth'       => array('SIMPLE_SMTP_AUTH', 1),
		'user'       => array('SIMPLE_SMTP_USER', ''),
		'pass'       => array('SIMPLE_SMTP_PASS', ''),
		'from_email' => array('SIMPLE_SMTP_FROM_EMAIL', ''),
		'from_name'  => array('SIMPLE_SMTP_FROM_NAME', ''),
	);

	/** Líneas de depuración SMTP durante el correo de prueba. */
	private $debug_log = array();
	private $testing   = false;

	public function __construct() {
		add_action('phpmailer_init', array($this, 'configure_phpmailer'), 999);
		add_filter('wp_mail_from', array($this, 'filter_from'), 999);
		add_filter('wp_mail_from_name', array($this, 'filter_from_name'), 999);
		add_action('wp_mail_failed', array($this, 'log_failure'));
		// Limpieza diaria de WordPress: aprovecharla para borrar los errores antiguos
		add_action('wp_scheduled_delete', array($this, 'purge_errors'));

		if (is_admin()) {
			add_action('admin_menu', array($this, 'add_menu'));
			add_action('admin_post_simple_smtp_save', array($this, 'handle_save'));
			add_action('admin_post_simple_smtp_test', array($this, 'handle_test'));
			add_action('admin_post_simple_smtp_clear_errors', array($this, 'handle_clear_errors'));
			add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'action_links'));
		}
	}

	// ─── Lectura de ajustes ────────────────────────────────────────────────

	/** ¿Este campo está fijado por una constante en wp-config.php? */
	private function is_locked($key) {
		return defined($this->fields[$key][0]);
	}

	/** Valor efectivo: constante si existe; si no, base de datos; si no, por defecto. */
	public function get($key) {
		if ($this->is_locked($key)) {
			return constant($this->fields[$key][0]);
		}
		$opts = get_option(self::OPTION, array());
		if ($key === 'pass') {
			return isset($opts['pass_enc']) ? $this->decrypt($opts['pass_enc']) : '';
		}
		return isset($opts[$key]) ? $opts[$key] : $this->fields[$key][1];
	}

	private function is_configured() {
		return (bool) $this->get('enabled') && $this->get('host') !== '';
	}

	// ─── Cifrado de la contraseña ──────────────────────────────────────────
	// La clave se deriva de las claves secretas de wp-config.php: quien tenga
	// solo la base de datos no puede leer la contraseña.

	private function key() {
		return hash('sha256', 'simple-smtp|' . wp_salt('auth') . wp_salt('secure_auth'), true);
	}

	private function encrypt($plain) {
		if ($plain === '') return '';
		$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()));
	}

	private function decrypt($stored) {
		if (!$stored) return '';
		$raw = base64_decode($stored, true);
		if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return '';
		$nonce  = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		$cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		$plain  = sodium_crypto_secretbox_open($cipher, $nonce, $this->key());
		return $plain === false ? '' : $plain;
	}

	/** La contraseña guardada ya no se puede descifrar (cambiaron las claves de wp-config.php). */
	private function pass_unreadable() {
		if ($this->is_locked('pass')) return false;
		$opts = get_option(self::OPTION, array());
		return !empty($opts['pass_enc']) && $this->decrypt($opts['pass_enc']) === '';
	}

	// ─── Envío ─────────────────────────────────────────────────────────────

	/** Remitente forzado: el configurado o, si no, el usuario SMTP si es un correo. */
	private function from_email() {
		$from = $this->get('from_email');
		if (!$from && is_email($this->get('user'))) {
			$from = $this->get('user');
		}
		return $from;
	}

	// wp_mail() valida el remitente antes de phpmailer_init: hay que fijarlo aquí también.
	public function filter_from($email) {
		if ($this->is_configured() && $this->from_email()) {
			return $this->from_email();
		}
		return $email;
	}

	public function filter_from_name($name) {
		if ($this->is_configured() && $this->get('from_name') !== '') {
			return $this->get('from_name');
		}
		return $name;
	}

	public function configure_phpmailer($mailer) {
		if (!$this->is_configured()) return;

		$mailer->isSMTP();
		$mailer->Host    = $this->get('host');
		$mailer->Port    = (int) $this->get('port');
		$mailer->Timeout = 20;

		$enc = $this->get('encryption');
		if ($enc === 'tls' || $enc === 'ssl') {
			$mailer->SMTPSecure = $enc;
		} else {
			$mailer->SMTPSecure  = '';
			$mailer->SMTPAutoTLS = false;
		}

		$mailer->SMTPAuth = (bool) $this->get('auth');
		if ($mailer->SMTPAuth) {
			$mailer->Username = $this->get('user');
			$mailer->Password = $this->get('pass');
		}

		// El remitente debe ser el buzón autorizado (SPF/DMARC). El nombre se
		// respeta si no se ha fijado uno (p. ej. el que pone WooCommerce).
		$from = $this->from_email();
		if ($from) {
			$name = $this->get('from_name');
			if ($name === '' || $name === null) {
				$name = $mailer->FromName;
			}
			$mailer->setFrom($from, $name, false);
			$mailer->Sender = $from;
		}

		if ($this->testing) {
			$mailer->SMTPDebug   = 2;
			$mailer->Debugoutput = function ($line) {
				$this->debug_log[] = trim($line);
			};
		}
	}

	/** Errores de los últimos ERROR_DAYS días (contienen destinatarios y asuntos: no se guardan más tiempo). */
	private function recent_errors() {
		$limit  = wp_date('Y-m-d H:i:s', time() - self::ERROR_DAYS * DAY_IN_SECONDS);
		$errors = get_option(self::ERRORS, array());
		return array_values(array_filter(is_array($errors) ? $errors : array(), function ($e) use ($limit) {
			return isset($e['time']) && $e['time'] >= $limit;
		}));
	}

	public function purge_errors() {
		$stored = get_option(self::ERRORS, array());
		if (!$stored) return;

		$recent = $this->recent_errors();
		if (!$recent) {
			delete_option(self::ERRORS);
		} elseif (count($recent) !== count($stored)) {
			update_option(self::ERRORS, $recent, false);
		}
	}

	public function log_failure($wp_error) {
		$data = $wp_error->get_error_data();
		$to   = isset($data['to']) ? implode(', ', (array) $data['to']) : '';
		$subj = isset($data['subject']) ? $data['subject'] : '';
		$msg  = $wp_error->get_error_message();

		$errors = $this->recent_errors();
		array_unshift($errors, array(
			'time'    => current_time('mysql'),
			'to'      => $to,
			'subject' => $subj,
			'error'   => $msg,
		));
		update_option(self::ERRORS, array_slice($errors, 0, self::MAX_ERRORS), false);

		if (function_exists('wc_get_logger')) {
			wc_get_logger()->error("Fallo al enviar a {$to} «{$subj}»: {$msg}", array('source' => 'simple-smtp'));
		} else {
			error_log("[Simple SMTP] Fallo al enviar a {$to} «{$subj}»: {$msg}");
		}
	}

	// ─── Administración ────────────────────────────────────────────────────

	public function add_menu() {
		add_options_page('Simple SMTP', 'Simple SMTP', 'manage_options', self::PAGE, array($this, 'render_page'));
	}

	public function action_links($links) {
		array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=' . self::PAGE)) . '">Ajustes</a>');
		return $links;
	}

	private function redirect($args) {
		wp_safe_redirect(add_query_arg($args, admin_url('options-general.php?page=' . self::PAGE)));
		exit;
	}

	public function handle_save() {
		if (!current_user_can('manage_options')) wp_die('No tienes permiso.');
		check_admin_referer('simple_smtp_save');

		$in   = wp_unslash($_POST);
		$old  = get_option(self::OPTION, array());
		$opts = $old;

		// Solo se aceptan textos (un campo enviado como array cuenta como vacío).
		$str = function ($key) use ($in) {
			return (isset($in[$key]) && is_string($in[$key])) ? $in[$key] : '';
		};

		$port = (int) $str('port');
		$enc  = $str('encryption');

		$opts['enabled']    = empty($in['enabled']) ? 0 : 1;
		$opts['host']       = sanitize_text_field($str('host'));
		$opts['port']       = ($port >= 1 && $port <= 65535) ? $port : 587;
		$opts['encryption'] = in_array($enc, array('tls', 'ssl', 'none'), true) ? $enc : 'tls';
		$opts['auth']       = empty($in['auth']) ? 0 : 1;
		$opts['user']       = sanitize_text_field($str('user'));
		$opts['from_email'] = sanitize_email($str('from_email'));
		$opts['from_name']  = sanitize_text_field($str('from_name'));

		// Contraseña: vacía = mantener la guardada. Casilla "borrar" = eliminarla.
		// No se sanea: puede contener cualquier carácter y nunca se imprime.
		$pass = $str('pass');
		if (!empty($in['pass_clear'])) {
			$opts['pass_enc'] = '';
		} elseif ($pass !== '') {
			$opts['pass_enc'] = $this->encrypt($pass);
		}

		// Los campos fijados en wp-config.php llegan deshabilitados: conservar lo anterior.
		foreach ($this->fields as $key => $_) {
			if ($this->is_locked($key) && $key !== 'pass') {
				if (isset($old[$key])) $opts[$key] = $old[$key]; else unset($opts[$key]);
			}
		}

		// La contraseña guardada solo vale para la conexión con la que se guardó. Si no, bastaría con
		// cambiar el servidor por otro y enviar una prueba para recibirla allí.
		if ($pass === '' && !empty($opts['pass_enc']) && !$this->is_locked('pass') && $this->connection_changed($old, $opts)) {
			$this->redirect(array('need_pass' => 1));
		}

		update_option(self::OPTION, $opts, false);
		$this->redirect(array('saved' => 1));
	}

	/** ¿Cambia el destino de la contraseña (servidor, puerto, cifrado o usuario)? */
	private function connection_changed($old, $new) {
		foreach (array('host', 'port', 'encryption', 'user') as $key) {
			$default = $this->fields[$key][1];
			$before  = isset($old[$key]) ? $old[$key] : $default;
			$after   = isset($new[$key]) ? $new[$key] : $default;
			if ((string) $before !== (string) $after) return true;
		}
		return false;
	}

	public function handle_test() {
		if (!current_user_can('manage_options')) wp_die('No tienes permiso.');
		check_admin_referer('simple_smtp_test');

		$to = (isset($_POST['test_to']) && is_string($_POST['test_to'])) ? sanitize_email(wp_unslash($_POST['test_to'])) : '';
		if (!is_email($to)) {
			$this->redirect(array('test' => 'bad_email'));
		}

		$this->testing   = true;
		$this->debug_log = array();
		$error           = '';
		$catch = function ($e) use (&$error) { $error = $e->get_error_message(); };
		add_action('wp_mail_failed', $catch);

		$ok = wp_mail(
			$to,
			'Prueba de Simple SMTP — ' . wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
			"Este es un correo de prueba enviado desde " . home_url() . " a través de Simple SMTP.\n\nSi lo recibes en la bandeja de entrada (no en spam), la configuración es correcta.\n\nServidor: " . $this->get('host') . ':' . $this->get('port')
		);

		remove_action('wp_mail_failed', $catch);
		$this->testing = false;

		// Dejar el mailer sin depuración por si se envía algo más en esta petición.
		global $phpmailer;
		if (is_object($phpmailer)) {
			$phpmailer->SMTPDebug = 0;
		}

		set_transient('simple_smtp_test_' . get_current_user_id(), array(
			'ok'    => $ok,
			'to'    => $to,
			'error' => $error,
			'debug' => $ok ? array() : $this->scrub_debug($this->debug_log),
		), 300);

		$this->redirect(array('test' => $ok ? 'ok' : 'fail'));
	}

	/**
	 * Quita las credenciales del registro de depuración: el usuario y la contraseña
	 * viajan en base64 durante AUTH LOGIN / AUTH PLAIN.
	 */
	private function scrub_debug($lines) {
		$user = (string) $this->get('user');
		$pass = (string) $this->get('pass');
		$secrets = array_filter(array(
			$pass,
			base64_encode($pass),
			base64_encode("\0" . $user . "\0" . $pass),
			base64_encode($user . "\0" . $user . "\0" . $pass),
		), 'strlen');

		$out = array();
		foreach ($lines as $line) {
			$out[] = str_replace($secrets, '[oculto]', $line);
		}
		return array_slice($out, -60);
	}

	public function handle_clear_errors() {
		if (!current_user_can('manage_options')) wp_die('No tienes permiso.');
		check_admin_referer('simple_smtp_clear_errors');
		delete_option(self::ERRORS);
		$this->redirect(array('cleared' => 1));
	}

	// ─── Pantalla ──────────────────────────────────────────────────────────

	private function locked_attr($key) {
		return $this->is_locked($key) ? ' disabled' : '';
	}

	private function locked_note($key) {
		if ($this->is_locked($key)) {
			echo '<p class="description">🔒 Definido en <code>wp-config.php</code> (<code>' . esc_html($this->fields[$key][0]) . '</code>).</p>';
		}
	}

	public function render_page() {
		if (!current_user_can('manage_options')) return;

		$enc      = $this->get('encryption');
		$opts     = get_option(self::OPTION, array());
		$has_pass = $this->is_locked('pass') ? ($this->get('pass') !== '') : !empty($opts['pass_enc']);
		$errors   = $this->recent_errors();
		$test     = get_transient('simple_smtp_test_' . get_current_user_id());
		if ($test) delete_transient('simple_smtp_test_' . get_current_user_id());
		?>
		<div class="wrap">
			<h1>Simple SMTP</h1>

			<?php if (!empty($_GET['saved'])) : ?>
				<div class="notice notice-success is-dismissible"><p>Ajustes guardados.</p></div>
			<?php endif; ?>
			<?php if (!empty($_GET['need_pass'])) : ?>
				<div class="notice notice-error"><p><strong>No se han guardado los cambios.</strong> Por seguridad, para cambiar el servidor, el puerto, el cifrado o el usuario hay que volver a escribir la contraseña. Si el nuevo servidor no la necesita, marca «Borrar la contraseña guardada».</p></div>
			<?php endif; ?>
			<?php if (!empty($_GET['cleared'])) : ?>
				<div class="notice notice-success is-dismissible"><p>Registro de errores vaciado.</p></div>
			<?php endif; ?>
			<?php if (isset($_GET['test']) && $_GET['test'] === 'bad_email') : ?>
				<div class="notice notice-error"><p>La dirección para la prueba no es válida.</p></div>
			<?php elseif ($test && $test['ok']) : ?>
				<div class="notice notice-success"><p>✅ Correo de prueba enviado a <strong><?php echo esc_html($test['to']); ?></strong>. Comprueba que llega a la bandeja de entrada y no a spam.</p></div>
			<?php elseif ($test) : ?>
				<div class="notice notice-error">
					<p>❌ No se pudo enviar el correo de prueba: <strong><?php echo esc_html($test['error']); ?></strong></p>
					<?php if (!empty($test['debug'])) : ?>
						<details><summary>Ver detalle técnico</summary>
							<pre style="white-space:pre-wrap;max-height:300px;overflow:auto"><?php echo esc_html(implode("\n", $test['debug'])); ?></pre>
						</details>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if (!defined('AUTH_KEY') || !defined('SECURE_AUTH_KEY') || AUTH_KEY === 'put your unique phrase here') : ?>
				<div class="notice notice-warning"><p>Tu <code>wp-config.php</code> no tiene claves secretas propias (<code>AUTH_KEY</code>, <code>SECURE_AUTH_KEY</code>…): la contraseña no queda bien protegida. Genera unas en <a href="https://api.wordpress.org/secret-key/1.1/salt/" target="_blank" rel="noopener">api.wordpress.org/secret-key</a>, o define <code>SIMPLE_SMTP_PASS</code> en <code>wp-config.php</code>.</p></div>
			<?php endif; ?>

			<?php if ($this->pass_unreadable()) : ?>
				<div class="notice notice-warning"><p>La contraseña guardada no se puede leer (probablemente cambiaron las claves de <code>wp-config.php</code>). Vuelve a escribirla.</p></div>
			<?php endif; ?>

			<?php if ($this->is_configured() && $this->get('auth') && !in_array($enc, array('tls', 'ssl'), true)) : ?>
				<div class="notice notice-error"><p>⚠️ <strong>La contraseña y los correos viajan sin cifrar</strong> y alguien podría leerlos por el camino. Elige TLS (puerto 587) o SSL (puerto 465) en «Cifrado».</p></div>
			<?php endif; ?>

			<?php if (!$this->is_configured()) : ?>
				<div class="notice notice-warning"><p>El envío por SMTP está <strong>inactivo</strong>: WordPress usa el método por defecto del servidor.</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="simple_smtp_save">
				<?php wp_nonce_field('simple_smtp_save'); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Activar</th>
						<td>
							<label><input type="checkbox" name="enabled" value="1" <?php checked($this->get('enabled')); echo $this->locked_attr('enabled'); ?>> Enviar los correos por SMTP</label>
							<?php $this->locked_note('enabled'); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ss-host">Servidor SMTP</label></th>
						<td>
							<input id="ss-host" type="text" class="regular-text" name="host" value="<?php echo esc_attr($this->get('host')); ?>" placeholder="mail.tudominio.com"<?php echo $this->locked_attr('host'); ?>>
							<?php $this->locked_note('host'); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ss-enc">Cifrado</label></th>
						<td>
							<select id="ss-enc" name="encryption"<?php echo $this->locked_attr('encryption'); ?>>
								<option value="tls" <?php selected($enc, 'tls'); ?>>TLS (STARTTLS) — normalmente puerto 587</option>
								<option value="ssl" <?php selected($enc, 'ssl'); ?>>SSL — normalmente puerto 465</option>
								<option value="none" <?php selected($enc, 'none'); ?>>Ninguno (no recomendado)</option>
							</select>
							<?php $this->locked_note('encryption'); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ss-port">Puerto</label></th>
						<td>
							<input id="ss-port" type="number" class="small-text" name="port" value="<?php echo esc_attr($this->get('port')); ?>"<?php echo $this->locked_attr('port'); ?>>
							<p class="description">En servidores de Hetzner los puertos 25 y 465 suelen estar bloqueados: usa 587 con TLS.</p>
							<?php $this->locked_note('port'); ?>
						</td>
					</tr>
					<tr>
						<th scope="row">Autenticación</th>
						<td>
							<label><input type="checkbox" name="auth" value="1" <?php checked($this->get('auth')); echo $this->locked_attr('auth'); ?>> El servidor requiere usuario y contraseña</label>
							<?php $this->locked_note('auth'); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ss-user">Usuario</label></th>
						<td>
							<input id="ss-user" type="text" class="regular-text" name="user" value="<?php echo esc_attr($this->get('user')); ?>" autocomplete="off"<?php echo $this->locked_attr('user'); ?>>
							<?php $this->locked_note('user'); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ss-pass">Contraseña</label></th>
						<td>
							<?php if ($this->is_locked('pass')) : ?>
								<input id="ss-pass" type="password" class="regular-text" value="" placeholder="••••••••" disabled>
								<?php $this->locked_note('pass'); ?>
							<?php else : ?>
								<input id="ss-pass" type="password" class="regular-text" name="pass" value="" autocomplete="new-password" placeholder="<?php echo $has_pass ? '•••••••• (guardada — déjala vacía para no cambiarla)' : ''; ?>">
								<?php if ($has_pass) : ?>
									<br><label><input type="checkbox" name="pass_clear" value="1"> Borrar la contraseña guardada</label>
								<?php endif; ?>
								<p class="description">Se guarda cifrada en la base de datos con las claves secretas de <code>wp-config.php</code>. Nunca se vuelve a mostrar, y hay que volver a escribirla si cambias el servidor, el puerto, el cifrado o el usuario.</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ss-from">Correo del remitente</label></th>
						<td>
							<input id="ss-from" type="email" class="regular-text" name="from_email" value="<?php echo esc_attr($this->get('from_email')); ?>" placeholder="Si se deja vacío, se usa el usuario"<?php echo $this->locked_attr('from_email'); ?>>
							<p class="description">Todos los correos saldrán con esta dirección. Debe ser el buzón con el que te autenticas (o uno permitido por el servidor), para que no acaben en spam.</p>
							<?php $this->locked_note('from_email'); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ss-name">Nombre del remitente</label></th>
						<td>
							<input id="ss-name" type="text" class="regular-text" name="from_name" value="<?php echo esc_attr($this->get('from_name')); ?>" placeholder="Si se deja vacío, se respeta el de cada plugin"<?php echo $this->locked_attr('from_name'); ?>>
							<?php $this->locked_note('from_name'); ?>
						</td>
					</tr>
				</table>
				<?php submit_button('Guardar ajustes'); ?>
			</form>

			<hr>
			<h2>Enviar correo de prueba</h2>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="simple_smtp_test">
				<?php wp_nonce_field('simple_smtp_test'); ?>
				<input type="email" class="regular-text" name="test_to" value="<?php echo esc_attr(wp_get_current_user()->user_email); ?>" required>
				<?php submit_button('Enviar prueba', 'secondary', 'submit', false); ?>
				<p class="description">Guarda los ajustes antes de enviar la prueba.</p>
			</form>

			<hr>
			<h2>Últimos errores de envío</h2>
			<p class="description">Se guardan los <?php echo (int) self::MAX_ERRORS; ?> últimos, durante un máximo de <?php echo (int) self::ERROR_DAYS; ?> días.</p>
			<?php if (!$errors) : ?>
				<p>No hay errores registrados. 👍</p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th>Fecha</th><th>Para</th><th>Asunto</th><th>Error</th></tr></thead>
					<tbody>
					<?php foreach ($errors as $e) : ?>
						<tr>
							<td><?php echo esc_html($e['time']); ?></td>
							<td><?php echo esc_html($e['to']); ?></td>
							<td><?php echo esc_html($e['subject']); ?></td>
							<td><?php echo esc_html($e['error']); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:10px">
					<input type="hidden" name="action" value="simple_smtp_clear_errors">
					<?php wp_nonce_field('simple_smtp_clear_errors'); ?>
					<?php submit_button('Vaciar registro', 'secondary small', 'submit', false); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}

new Simple_SMTP();
