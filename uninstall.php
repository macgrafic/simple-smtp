<?php
/**
 * Desinstalación de Simple SMTP: borra todo lo que el plugin guarda en la base de datos.
 *
 * - simple_smtp_settings          ajustes (incluida la contraseña cifrada)
 * - simple_smtp_errors            registro de los últimos errores de envío
 * - simple_smtp_test_{usuario}    resultado temporal del correo de prueba (transient)
 * - external_updates-simple-smtp  estado del comprobador de actualizaciones (Plugin Update Checker)
 * - puc_manual_check_errors-…     error temporal de "comprobar actualizaciones"
 * - puc_cron_check_updates-…      tarea programada de actualizaciones (WordPress ya la quita al desactivar)
 */

// Seguridad: solo ejecutar durante la desinstalación de WordPress
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

function simple_smtp_uninstall_site() {
	global $wpdb;

	delete_option('simple_smtp_settings');
	delete_option('simple_smtp_errors');

	// Transients del correo de prueba (uno por usuario que lo haya usado).
	$wpdb->query($wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like('_transient_simple_smtp_') . '%',
		$wpdb->esc_like('_transient_timeout_simple_smtp_') . '%'
	));

	wp_clear_scheduled_hook('puc_cron_check_updates-simple-smtp');
}

if (is_multisite()) {
	foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $site_id) {
		switch_to_blog($site_id);
		simple_smtp_uninstall_site();
		restore_current_blog();
	}
} else {
	simple_smtp_uninstall_site();
}

// Datos de red (en una instalación normal equivalen a opciones del sitio).
delete_site_option('external_updates-simple-smtp');
delete_site_transient('puc_manual_check_errors-simple-smtp');
