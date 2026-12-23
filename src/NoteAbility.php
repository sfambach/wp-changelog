<?php
/**
 * Ability wpc/add-note: append one entry to the Log-Liste of a post in one call.
 *
 * Saves a client (an AI agent over MCP) from reading the whole post and rebuilding
 * the block markup just to add a line to the change log. Optional text
 * replacements go into the same single write, so a post edit and its log entry
 * cost one request instead of three.
 *
 * @package WPChangelog
 */

namespace WPChangelog;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and runs the add-note ability.
 */
class NoteAbility {

	public const CATEGORY = 'wp-changelog';

	public const NAME = 'wpc/add-note';

	/**
	 * Longest accepted comment; a log entry is a short line, not a section.
	 */
	public const MAX_COMMENT = 500;

	/**
	 * Hook into the Abilities API; does nothing on sites without it.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'register_ability' ] );
	}

	/**
	 * @return void
	 */
	public function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'Change log', 'wp-changelog' ),
				'description' => __( 'Read and add entries of the Log-Liste of posts and pages.', 'wp-changelog' ),
			]
		);
	}

	/**
	 * @return void
	 */
	public function register_ability() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			self::NAME,
			[
				'label'               => __( 'Add a log entry to a post', 'wp-changelog' ),
				'description'         => __( 'Appends one entry (date, comment, author = current user) to the first Log-Liste block (wpc/multi-change-note) of a post or page, without reading or sending the post. Optional replacements (search, replace, count = how often search must occur, default 1) are applied in the same single write; if any count differs, nothing is written. An entry with the same date and comment that is already there is not added twice (safe to repeat after a timeout). dry_run (default true) writes nothing and answers what would change. A post without a Log-Liste block is refused. Saved as a normal post update, so WordPress keeps a revision.', 'wp-changelog' ),
				'category'            => self::CATEGORY,
				'input_schema'        => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'      => [ 'type' => 'integer', 'minimum' => 1 ],
						'comment'      => [
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => self::MAX_COMMENT,
							'description' => __( 'The entry, a few words.', 'wp-changelog' ),
						],
						'date'         => [
							'type'        => 'string',
							'description' => __( 'd.m.Y; empty means today in the site time zone.', 'wp-changelog' ),
						],
						'replacements' => [
							'type'  => 'array',
							'items' => [
								'type'                 => 'object',
								'properties'           => [
									'search'  => [ 'type' => 'string', 'minLength' => 1 ],
									'replace' => [ 'type' => 'string' ],
									'count'   => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
								],
								'required'             => [ 'search', 'replace' ],
								'additionalProperties' => false,
							],
						],
						'dry_run'      => [ 'type' => 'boolean', 'default' => true ],
					],
					'required'             => [ 'post_id', 'comment' ],
					'additionalProperties' => false,
				],
				'execute_callback'    => [ $this, 'execute' ],
				'permission_callback' => [ $this, 'can_edit' ],
				'meta'                => [
					'show_in_rest' => true,
					'public'       => true,
					'annotations'  => [
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					],
				],
			]
		);
	}

	/**
	 * Only who may edit this very post may add to its log.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public function can_edit( $input = null ) {
		$post_id = is_array( $input ) ? (int) ( $input['post_id'] ?? 0 ) : 0;

		return $post_id > 0 && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * @param mixed $input Ability input.
	 * @return array|WP_Error
	 */
	public function execute( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$post_id = (int) ( $input['post_id'] ?? 0 );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return new WP_Error( 'wpc_no_post', __( 'There is no post with this id.', 'wp-changelog' ) );
		}

		$comment = trim( sanitize_text_field( (string) ( $input['comment'] ?? '' ) ) );
		if ( '' === $comment || mb_strlen( $comment ) > self::MAX_COMMENT ) {
			return new WP_Error( 'wpc_bad_comment', __( 'The comment must have 1 to 500 characters.', 'wp-changelog' ) );
		}

		$date = trim( (string) ( $input['date'] ?? '' ) );
		if ( '' === $date ) {
			$date = wp_date( 'd.m.Y' );
		} elseif ( ! self::is_date( $date ) ) {
			return new WP_Error( 'wpc_bad_date', __( 'The date must be written as d.m.Y.', 'wp-changelog' ) );
		}

		$user = wp_get_current_user();
		$row  = [
			'author'    => $user && $user->exists() ? (string) $user->user_login : '',
			'changedAt' => wp_date( 'd.m.Y' ) === $date ? time() : Helpers::parse_date_to_timestamp( $date ),
			'comment'   => $comment,
			'date'      => $date,
			'id'        => Helpers::generate_row_id(),
		];

		$replacements = is_array( $input['replacements'] ?? null ) ? $input['replacements'] : [];
		$change       = self::change_content( (string) $post->post_content, $row, $replacements );

		if ( is_wp_error( $change ) ) {
			return $change;
		}

		$answer = [
			'post_id'      => $post_id,
			'dry_run'      => ! isset( $input['dry_run'] ) || false !== $input['dry_run'],
			'entry'        => $change['added'] ? $row : null,
			'already_there' =>! $change['added'],
			'entries'      => $change['entries'],
			'replacements' => $change['replacements'],
			'written'      => false,
		];

		if ( $answer['dry_run'] || $change['content'] === $post->post_content ) {
			return $answer;
		}

		$result = wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => wp_slash( $change['content'] ),
			],
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$answer['written']  = true;
		$answer['modified'] = get_post_field( 'post_modified', $post_id );

		return $answer;
	}

	/**
	 * The new post content: replacements applied, then the entry appended to the first Log-Liste.
	 *
	 * Works on the stored markup and touches only the replaced text and the one
	 * block comment, so the rest of the post stays byte for byte as it was.
	 *
	 * @param string $content      Stored post content.
	 * @param array  $row          The entry to append.
	 * @param array  $replacements List of {search, replace, count}.
	 * @return array|WP_Error {content, added, entries, replacements}
	 */
	public static function change_content( $content, array $row, array $replacements ) {
		$report = [];

		foreach ( $replacements as $index => $replacement ) {
			$search   = (string) ( $replacement['search'] ?? '' );
			$expected = max( 1, (int) ( $replacement['count'] ?? 1 ) );
			$found    = '' === $search ? 0 : substr_count( $content, $search );
			$report[] = [
				'index'    => $index,
				'expected' => $expected,
				'found'    => $found,
			];

			if ( $found !== $expected ) {
				return new WP_Error(
					'wpc_replacement_count',
					sprintf(
						/* translators: 1: index of the replacement, 2: expected count, 3: found count */
						__( 'Replacement %1$d should occur %2$d times but occurs %3$d times; nothing was written.', 'wp-changelog' ),
						$index,
						$expected,
						$found
					),
					[ 'replacements' => $report ]
				);
			}

			$content = str_replace( $search, (string) ( $replacement['replace'] ?? '' ), $content );
		}

		$names   = implode( '|', array_map( 'preg_quote', Helpers::multi_change_note_block_names() ) );
		$pattern = '#<!--\s+wp:(' . $names . ')(?:\s+(\{.*?\}))?\s+/-->#s';

		if ( ! preg_match( $pattern, $content, $match, PREG_OFFSET_CAPTURE ) ) {
			return new WP_Error( 'wpc_no_log_block', __( 'The post has no Log-Liste block (wpc/multi-change-note); add one in the editor first.', 'wp-changelog' ) );
		}

		$attributes = [];
		if ( isset( $match[2] ) && '' !== $match[2][0] ) {
			$attributes = json_decode( $match[2][0], true );
			if ( ! is_array( $attributes ) ) {
				return new WP_Error( 'wpc_bad_log_block', __( 'The attributes of the Log-Liste block cannot be read; nothing was written.', 'wp-changelog' ) );
			}
		}

		$rows = isset( $attributes['rows'] ) && is_array( $attributes['rows'] ) ? $attributes['rows'] : [];

		foreach ( $rows as $existing ) {
			if ( ( $existing['date'] ?? '' ) === $row['date'] && ( $existing['comment'] ?? '' ) === $row['comment'] ) {
				return [
					'content'      => $content,
					'added'        => false,
					'entries'      => count( $rows ),
					'replacements' => $report,
				];
			}
		}

		$rows[]             = $row;
		$attributes['rows'] = $rows;
		$block              = get_comment_delimited_block_content( $match[1][0], $attributes, '' );

		return [
			'content'      => substr_replace( $content, $block, $match[0][1], strlen( $match[0][0] ) ),
			'added'        => true,
			'entries'      => count( $rows ),
			'replacements' => $report,
		];
	}

	/**
	 * @param string $date Candidate in d.m.Y.
	 * @return bool
	 */
	private static function is_date( $date ) {
		if ( ! preg_match( '/^(\d{2})\.(\d{2})\.(\d{4})$/', $date, $parts ) ) {
			return false;
		}

		return checkdate( (int) $parts[2], (int) $parts[1], (int) $parts[3] );
	}
}
