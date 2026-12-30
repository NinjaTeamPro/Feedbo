<?php
namespace Feedbo\Classes;

defined( 'ABSPATH' ) || exit;

/**
 * Permission callbacks for the REST API.
 *
 * The board is always resolved from the object being changed (post, comment), never from
 * a board id sent next to it, so a role on one board gives no access to another.
 */
class Permission {

	const VIEW        = 'view';        // Public board, or a member of it.
	const PARTICIPATE = 'participate'; // Can view, and is logged in or the board allows anonymous.
	const MODERATE    = 'moderate';    // Owner, Admin or Moderator.
	const MANAGE      = 'manage';      // Owner or Admin.

	const ROLES = array( 'Owner', 'Admin', 'Moderator', 'Member', 'Delete' );

	/* ---- Callback factories: $path is a dotted path into the request params ---- */

	public static function board( $path, $action ) {
		return function ( $request ) use ( $path, $action ) {
			return self::result( self::can( $action, self::boardByKey( self::param( $request, $path ) ) ) );
		};
	}

	public static function term( $path, $action ) {
		return function ( $request ) use ( $path, $action ) {
			return self::result( self::can( $action, self::id( self::param( $request, $path ) ) ) );
		};
	}

	public static function post( $path, $action ) {
		return function ( $request ) use ( $path, $action ) {
			return self::result( self::can( $action, self::boardByPost( self::param( $request, $path ) ) ) );
		};
	}

	public static function comment( $path, $action ) {
		return function ( $request ) use ( $path, $action ) {
			$comment = self::getComment( self::param( $request, $path ) );
			return self::result( $comment && self::can( $action, self::boardByPost( $comment->comment_post_ID ) ) );
		};
	}

	public static function cap( $capability ) {
		return function () use ( $capability ) {
			return self::result( current_user_can( $capability ) );
		};
	}

	/* ---- Callbacks for routes with their own rules ---- */

	public static function loggedIn() {
		return self::result( is_user_logged_in() );
	}

	public static function subscribe( $request ) {
		return self::result( is_user_logged_in() && self::can( self::VIEW, self::boardByPost( self::param( $request, 'post.post_id' ) ) ) );
	}

	public static function addComment( $request ) {
		$board = self::boardByPost( self::param( $request, 'comment.id' ) );
		return self::result(
			self::can( self::PARTICIPATE, $board )
			&& self::id( self::param( $request, 'comment.termId' ) ) === $board
		);
	}

	public static function updateComment( $request ) {
		$comment = self::getComment( self::param( $request, 'commentId' ) );
		if ( ! $comment || self::id( self::param( $request, 'postId' ) ) !== (int) $comment->comment_post_ID ) {
			return self::result( false );
		}
		$board = self::boardByPost( $comment->comment_post_ID );
		return self::result(
			self::boardByKey( self::param( $request, 'termId' ) ) === $board && self::canEditComment( $comment, $board )
		);
	}

	public static function deleteComment( $request ) {
		$comment = self::getComment( self::param( $request, 'comment.comment_ID' ) );
		return self::result( $comment && self::canEditComment( $comment, self::boardByPost( $comment->comment_post_ID ) ) );
	}

	/**
	 * Admins manage everyone except owners, and cannot make anyone an owner.
	 */
	public static function changeRole( $request ) {
		$board = self::boardByKey( self::param( $request, 'term_id' ) );
		$role  = self::param( $request, 'user_role' );
		$email = self::param( $request, 'user_email' );
		if ( ! self::can( self::MANAGE, $board ) || ! in_array( $role, self::ROLES, true ) || ! is_string( $email ) ) {
			return self::result( false );
		}
		if ( 1 === self::level( $board ) ) {
			return true;
		}
		return self::result( 'Owner' !== $role && 1 !== self::levelByEmail( $board, $email ) );
	}

	/**
	 * Board roles are matched by email, so nobody may move to an email that already has an account or a role.
	 */
	public static function updateAccount( $request ) {
		$user  = wp_get_current_user();
		$email = self::param( $request, 'email' );
		if ( ! $user->exists() || ! is_string( $email ) || ! is_email( $email ) ) {
			return self::result( false );
		}
		if ( 0 === strcasecmp( $email, $user->user_email ) ) {
			return true;
		}
		global $wpdb;
		$has_role = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->prefix}term_users WHERE user_email = %s LIMIT 1", $email ) );
		return self::result( ! email_exists( $email ) && ! $has_role );
	}

	/**
	 * Called from the invite link on the login page, before the invited person has logged in.
	 */
	public static function acceptInvite( $request ) {
		$board = self::boardByKey( self::param( $request, 'id' ) );
		$email = self::param( $request, 'email' );
		return self::result( $board && is_string( $email ) && null !== self::levelByEmail( $board, $email ) );
	}

	public static function ownBoards( $request ) {
		$user  = wp_get_current_user();
		$email = self::param( $request, 'user' );
		return self::result( $user->exists() && is_string( $email ) && 0 === strcasecmp( wp_unslash( $email ), $user->user_email ) );
	}

	/* ---- Rules ---- */

	public static function can( $action, $boardId ) {
		$setting = $boardId ? get_term_meta( $boardId, 'board_Setting', true ) : null;
		if ( ! is_array( $setting ) ) {
			return false;
		}
		$level = self::level( $boardId );
		$view  = null !== $level || 'public' === ( $setting['visibility'] ?? '' );
		switch ( $action ) {
			case self::VIEW:
				return $view;
			case self::PARTICIPATE:
				return $view && ( is_user_logged_in() || false !== strpos( (string) ( $setting['features'] ?? '' ), 'anonymous' ) );
			case self::MODERATE:
				return null !== $level && $level <= 3;
			case self::MANAGE:
				return null !== $level && $level <= 2;
		}
		return false;
	}

	public static function canModeratePost( $postId ) {
		return self::can( self::MODERATE, self::boardByPost( $postId ) );
	}

	/**
	 * Only managers see the whole team; anyone else gets their own row, which is all the UI needs.
	 */
	public static function visibleTeam( $team, $boardId ) {
		if ( self::can( self::MANAGE, $boardId ) ) {
			return $team;
		}
		$own = wp_get_current_user()->user_email;
		return array_values(
			array_filter(
				$team,
				function ( $row ) use ( $own ) {
					return $own && 0 === strcasecmp( $row['user_email'], $own );
				}
			)
		);
	}

	private static function canEditComment( $comment, $boardId ) {
		if ( self::can( self::MANAGE, $boardId ) ) {
			return true;
		}
		return is_user_logged_in() && (int) $comment->user_id === get_current_user_id() && self::can( self::VIEW, $boardId );
	}

	/**
	 * Current user's level on a board (1 Owner ... 4 Member), or null if not a member.
	 */
	private static function level( $boardId ) {
		if ( current_user_can( 'manage_options' ) ) {
			return 1;
		}
		$user = wp_get_current_user();
		return $user->exists() ? self::levelByEmail( $boardId, $user->user_email ) : null;
	}

	private static function levelByEmail( $boardId, $email ) {
		if ( ! $email ) {
			return null;
		}
		global $wpdb;
		$level = $wpdb->get_var(
			$wpdb->prepare( "SELECT MIN(level) FROM {$wpdb->prefix}term_users WHERE term_id = %d AND user_email = %s AND level > 0", $boardId, $email )
		);
		return null === $level ? null : (int) $level;
	}

	/* ---- Resolving the target ---- */

	private static function boardByKey( $key ) {
		return is_scalar( $key ) && '' !== (string) $key ? (int) PageLoad::getInstance()->getTermByKey( $key ) : 0;
	}

	private static function boardByPost( $postId ) {
		$post = self::id( $postId ) ? get_post( self::id( $postId ) ) : null;
		if ( ! $post || 'vote' !== $post->post_type ) {
			return 0;
		}
		$terms = wp_get_object_terms( $post->ID, 'category', array( 'fields' => 'ids' ) );
		return is_wp_error( $terms ) || empty( $terms ) ? 0 : (int) $terms[0];
	}

	private static function getComment( $commentId ) {
		return self::id( $commentId ) ? get_comment( self::id( $commentId ) ) : null;
	}

	/**
	 * Strict on purpose: some handlers put these ids straight into SQL.
	 */
	private static function id( $value ) {
		return is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ? (int) $value : 0;
	}

	/**
	 * Read a param from the same place the handlers do: $_REQUEST for GET routes, the request otherwise.
	 */
	private static function param( $request, $path ) {
		$value = in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ? $_REQUEST : wp_unslash( $request->get_params() );
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $value ) || ! isset( $value[ $key ] ) ) {
				return null;
			}
			$value = $value[ $key ];
		}
		return $value;
	}

	private static function result( $allowed ) {
		return $allowed ? true : new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'feedbo' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}
}
