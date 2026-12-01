<?php
// Seguridad: solo ejecutar durante la desinstalación de WordPress
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

delete_option('simple_smtp_settings');
delete_option('simple_smtp_errors');
