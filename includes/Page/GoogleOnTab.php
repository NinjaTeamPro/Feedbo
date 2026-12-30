<?php

namespace Feedbo\Page;

defined( 'ABSPATH' ) || exit;
if ( ! class_exists( 'GoogleOnTab' ) ) {
	class GoogleOnTab {



		const GOOGLE_CLIENT_ID = '732127190575-mtdvbmflr8vcs8ac3it7s5eqc3ujb968.apps.googleusercontent.com';
		const GOOGLE_CERTS_URL = 'https://www.googleapis.com/oauth2/v1/certs';
		const CERTS_TRANSIENT  = 'feedbo_google_certs';

		protected static $instance = null;

		public static function getInstance() {
			if ( null == self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		private function __construct() {

			add_action( 'login_enqueue_scripts', array( $this, 'login_enqueue_scripts' ), 10 );
			add_filter( 'get_avatar_url', array( $this, 'get_avatar_url' ), 10, 3 );

			add_action( 'wp_ajax_feebo_connect_google_on_tab', array( $this, 'feebo_connect_google_on_tab' ) );
			add_action( 'wp_ajax_nopriv_feebo_connect_google_on_tab', array( $this, 'feebo_connect_google_on_tab' ) );
		}

		public function login_enqueue_scripts() {
			wp_register_script( 'feebo-one-tap-client-js', 'https://accounts.google.com/gsi/client', array(), FB_PLUGIN_VERSION, true );
			wp_enqueue_script( 'feebo-one-tap-client-js' );

			wp_enqueue_script( 'frontend-js', FB_PLUGIN_URL . 'assets/js/frontend.js', array( 'jquery' ), FB_PLUGIN_VERSION, true );
			wp_localize_script(
				'frontend-js',
				'feedboData',
				array(
					'login_page' => in_array( $GLOBALS['pagenow'], array( 'wp-login.php', 'wp-register.php' ) ) ? 'yes' : 'no',
					'domain'     => home_url( '/' ),
					'ajaxurl'    => admin_url( 'admin-ajax.php' ),
					'nonce'      => wp_create_nonce( 'feebo-login-nonce' ),
					'client_id'  => self::GOOGLE_CLIENT_ID,
				)
			);
			if ( ! is_user_logged_in() ) {
				wp_enqueue_script( 'feebo-google-tap', FB_PLUGIN_URL . 'assets/js/google-tab.js', array( 'jquery' ), FB_PLUGIN_VERSION, true );
			}

		}

		public function register_or_login_user( $payload, $redirect_uri ) {
			$user_email = sanitize_email( $payload['email'] );
			$wp_user    = get_user_by( 'email', $user_email );

			if ( $wp_user ) {
				$user_id = $wp_user->ID;
				$this->login_user( $user_id, $payload, esc_url_raw( $redirect_uri ) );
			} else {
				$this->register_user( $payload, esc_url_raw( $redirect_uri ) );
			}

		}


		public function get_avatar_url( $avatar, $id_or_email, $args = null ) {
			if ( is_numeric( $id_or_email ) && $id_or_email > 0 ) {    // Check if we have an user identifier
				$user_id = $id_or_email;
			} elseif ( is_string( $id_or_email ) && ( $user = get_user_by( 'email', $id_or_email ) ) ) {    // Check if we have an user email
				$user_id = $user->ID;
			} elseif ( is_object( $id_or_email ) && property_exists( $id_or_email, 'user_id' ) && is_numeric( $id_or_email->user_id ) ) {     // Check if we have an user object
				$user_id = $id_or_email->user_id;
			} else {        // None found
				$user_id = false;
			}

			if ( $user_id ) {
				$feedbo_avatar = get_user_meta( $user_id, 'feedbo_user_avatar', true );
				if ( ! empty( $feedbo_avatar ) ) {
					return $feedbo_avatar;
				}
			}
			return $avatar;
		}

		public function update_user( $payload, $user_id ) {
			$given_name = $payload['given_name'];
			$user_data  = array(
				'ID'           => $user_id,
				'first_name'   => $given_name,
				'last_name'    => $payload['family_name'],
				'display_name' => $payload['name'],
			);
			$avatar_url = $payload['picture'];
			wp_update_user( $user_data );
			update_user_meta( $user_id, 'feedbo_user_avatar', esc_url_raw( $avatar_url ) );
			update_user_meta( $user_id, 'nickname', $given_name );
		}

		public function register_user( $payload, $redirect_uri ) {

			$username_parts = array();
			if ( isset( $payload['given_name'] ) ) {
				$username_parts[] = sanitize_user( $payload['given_name'], true );
			}

			if ( isset( $payload['family_name'] ) ) {
				$username_parts[] = sanitize_user( $payload['family_name'], true );
			}

			if ( empty( $username_parts ) ) {
				$email_parts      = explode( '@', $payload['email'] );
				$email_username   = $email_parts[0];
				$username_parts[] = sanitize_user( $email_username, true );
			}

			$username = strtolower( implode( '.', $username_parts ) );

			$default_user_name = $username;
			$suffix            = 1;
			while ( username_exists( $username ) ) {
				$username = $default_user_name . $suffix;
				$suffix++;
			}

			$random_password = wp_generate_password();
			$user_id         = wp_create_user( sanitize_user( $username ), $random_password, $payload['email'] );
			$this->update_user( $payload, $user_id );
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id, true );

		}

		public function login_user( $user_id, $payload, $redirect_uri ) {
			$this->update_user( $payload, $user_id );
			wp_clear_auth_cookie();
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id, true );

		}

		public function feebo_connect_google_on_tab() {
			check_ajax_referer( 'feebo-login-nonce', 'nonce', true );
			if ( isset( $_POST['credential'] ) && is_string( $_POST['credential'] ) ) {
				$payload = $this->verify_google_token( wp_unslash( $_POST['credential'] ) );
				if ( ! $payload ) {
					wp_send_json_error( array( 'message' => 'Invalid Google credential.' ), 401 );
				}
				$redirect_uri = isset( $_POST['redirect_uri'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_uri'] ) ) : home_url( '/' );
				$this->register_or_login_user( $payload, $redirect_uri );
				if ( isset( $_COOKIE['feedbo_previous_url'] ) ) {
					$feedbo_previous_url = sanitize_text_field( $_COOKIE['feedbo_previous_url'] );
					if ( ! str_contains( $feedbo_previous_url, 'wp-login.php' ) && ! str_contains( $feedbo_previous_url, 'wp-register.php' ) ) {
						$redirect_uri = $feedbo_previous_url;
					}
				}

				try {
					wp_send_json_success(
						array(
							'success'      => true,
							'redirect_uri' => $redirect_uri,
						)
					);
				} catch ( \Exception $e ) {
					wp_send_json_error( $e );
				}
			}
			wp_send_json_error( array( 'message' => 'Missing Google credential.' ), 400 );
		}

		/**
		 * Verify a Google ID token (RS256 JWT) and return its claims, or false if it cannot be trusted.
		 */
		private function verify_google_token( $token ) {
			$parts = explode( '.', $token );
			if ( 3 !== count( $parts ) ) {
				return false;
			}

			$header    = json_decode( $this->base64url_decode( $parts[0] ), true );
			$claims    = json_decode( $this->base64url_decode( $parts[1] ), true );
			$signature = $this->base64url_decode( $parts[2] );

			if ( ! is_array( $header ) || ! is_array( $claims ) || 'RS256' !== ( $header['alg'] ?? '' ) || ! is_string( $header['kid'] ?? null ) ) {
				return false;
			}

			$certs = $this->get_google_certs();
			if ( empty( $certs[ $header['kid'] ] ) ) {
				return false;
			}
			if ( 1 !== openssl_verify( $parts[0] . '.' . $parts[1], $signature, $certs[ $header['kid'] ], OPENSSL_ALGO_SHA256 ) ) {
				return false;
			}

			// The token must be issued by Google, for this site, and still be valid.
			if ( self::GOOGLE_CLIENT_ID !== ( $claims['aud'] ?? '' )
				|| ! in_array( $claims['iss'] ?? '', array( 'https://accounts.google.com', 'accounts.google.com' ), true )
				|| (int) ( $claims['exp'] ?? 0 ) <= time()
				|| true !== ( $claims['email_verified'] ?? false )
				|| ! is_string( $claims['email'] ?? null )
				|| ! is_email( $claims['email'] )
			) {
				return false;
			}

			return $claims;
		}

		private function base64url_decode( $value ) {
			return (string) base64_decode( strtr( $value, '-_', '+/' ) );
		}

		/**
		 * Google's public certificates keyed by key id, cached for as long as Google allows.
		 */
		private function get_google_certs() {
			$certs = get_transient( self::CERTS_TRANSIENT );
			if ( is_array( $certs ) ) {
				return $certs;
			}

			$response = wp_remote_get( self::GOOGLE_CERTS_URL );
			if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
				return array();
			}
			$certs = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $certs ) || empty( $certs ) ) {
				return array();
			}

			$cache_control = (string) wp_remote_retrieve_header( $response, 'cache-control' );
			$ttl           = preg_match( '/max-age=(\d+)/', $cache_control, $matches ) ? (int) $matches[1] : 0;
			set_transient( self::CERTS_TRANSIENT, $certs, max( $ttl, 5 * MINUTE_IN_SECONDS ) );

			return $certs;
		}

	}
}
