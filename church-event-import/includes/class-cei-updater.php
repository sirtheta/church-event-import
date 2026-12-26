<?php
defined( 'ABSPATH' ) || exit;

/** Tells WordPress about new GitHub releases. The built-in updater does the rest. */
class CEI_Updater {

	const REPO = 'https://github.com/sirtheta/church-event-import';
	const SLUG = 'church-event-import';

	public static function register() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
	}

	/** WordPress calls this filter on every update check because of the «Update URI» in the plugin header. */
	public static function check( $update, array $plugin, string $file ) {
		if ( self::REPO !== $plugin['UpdateURI'] ) {
			return $update;
		}
		// This address redirects to the newest release. Unlike the GitHub API it has no hourly limit per server.
		$response = wp_remote_head( self::REPO . '/releases/latest/download/church-event-import.zip', array( 'timeout' => 10 ) );
		$package  = (string) wp_remote_retrieve_header( $response, 'location' );
		$found    = preg_match( '~^' . preg_quote( self::REPO, '~' ) . '/releases/download/v([\d.]+)/church-event-import\.zip$~D', $package, $match );
		// Without an answer, report the installed version. Otherwise WordPress hides the switch for automatic updates.
		return array(
			'slug'    => self::SLUG,
			'version' => $found ? $match[1] : $plugin['Version'],
			'url'     => self::REPO . '/releases',
			'package' => $found ? $package : '',
		);
	}

	/** Fills the «View details» dialog. WordPress would otherwise look for the plugin on wordpress.org. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		return (object) array(
			'name'     => 'Veranstaltungs-Import',
			'slug'     => self::SLUG,
			'external' => true,
			'sections' => array(
				'changelog' => '<p><a href="' . self::REPO . '/releases">Alle Versionen und Änderungen auf GitHub</a></p>',
			),
		);
	}
}
