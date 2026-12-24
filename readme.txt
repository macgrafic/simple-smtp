=== Simple SMTP ===
Contributors: pakocastilla
Tags: smtp, email, mail, woocommerce, phpmailer
Requires at least: 5.8
Tested up to: 7.2
Stable tag: 1.1.1
Requires PHP: 8.4
License: GPL2
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Envía todos los correos de WordPress a través de un servidor SMTP.

== Description ==

* Configurable desde Ajustes → Simple SMTP.
* La contraseña se guarda cifrada (con las claves secretas de wp-config.php) y nunca se vuelve a mostrar.
* Cualquier ajuste se puede fijar en wp-config.php; en ese caso el campo aparece bloqueado en la pantalla.
* Fuerza el remitente al buzón autorizado para cumplir SPF/DMARC.
* Botón de correo de prueba con detalle técnico si falla.
* Registro de los últimos errores de envío, que se borran a los 30 días (también en WooCommerce → Estado → Registros, fuente "simple-smtp").

== Constantes opcionales para wp-config.php ==

    define('SIMPLE_SMTP_HOST', 'mail.tudominio.com');
    define('SIMPLE_SMTP_PORT', 587);
    define('SIMPLE_SMTP_ENCRYPTION', 'tls'); // tls | ssl | none
    define('SIMPLE_SMTP_AUTH', true);
    define('SIMPLE_SMTP_USER', 'info@tudominio.com');
    define('SIMPLE_SMTP_PASS', '********');
    define('SIMPLE_SMTP_FROM_EMAIL', 'info@tudominio.com');
    define('SIMPLE_SMTP_FROM_NAME', 'Mi tienda');
    define('SIMPLE_SMTP_ENABLED', true);

== Changelog ==

= 1.1.1 =
* Corrección importante: WordPress ofrecía como actualización otro plugin de WordPress.org con el mismo nombre. Las actualizaciones llegan ahora solo desde GitHub (Update URI).

= 1.1.0 =
* Seguridad: para cambiar el servidor, el puerto, el cifrado o el usuario hay que volver a escribir la contraseña.
* Seguridad: aviso si la contraseña se envía sin cifrar.
* Privacidad: los errores de envío se borran a los 30 días.
* Requiere PHP 8.4. Sin avisos de funciones obsoletas en PHP 8.4 y 8.5.
* El comprobador de actualizaciones solo se carga en la administración, el cron y WP-CLI.

= 1.0.1 =
* Seguridad: validación más estricta de los campos del formulario.
* Seguridad: las credenciales se ocultan siempre del detalle técnico del correo de prueba.
* Aviso si wp-config.php no tiene claves secretas propias.
* Desinstalación completa: borra ajustes, errores, datos temporales, datos del comprobador de actualizaciones y su tarea programada (también en multisitio).

= 1.0.0 =
* Versión inicial.
