<?php

declare( strict_types=1 );

namespace RebelCode\McpAiAgent\Approvals;

use RebelCode\McpAiAgent\Admin\Screens\Screens;
use RebelCode\McpAiAgent\Safety\Grants;
use RebelCode\McpAiAgent\Safety\Guard;
use RebelCode\McpAiAgent\Safety\Tier;

defined( 'ABSPATH' ) || exit;

/**
 * The page an approval email links to, served through admin-post.php for
 * signed-in and signed-out visitors alike. Opening a link only shows what it
 * will do; the decision is a POST from that page with a nonce, so mail
 * scanners that fetch links can't approve anything. Wrong, used and expired
 * tokens all get the same page.
 */
final class Endpoint {

	public const ACTION = 'mcpaa_approval_link';

	public const RATE_WINDOW = 10 * MINUTE_IN_SECONDS;

	public static function boot(): void {
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function handle(): void {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Referrer-Policy: no-referrer', true );
			header( 'X-Frame-Options: DENY', true );
			header( 'Content-Type: text/html; charset=UTF-8', true );
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- process() verifies the nonce on POST; GET never acts.
		$params = 'POST' === $method ? wp_unslash( $_POST ) : wp_unslash( $_GET );
		$page   = self::process( $method, is_array( $params ) ? $params : array() );
		status_header( $page['code'] );
		echo self::render( $page ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value.
		exit;
	}

	/**
	 * @param array<string,mixed> $params Unslashed request parameters.
	 * @return array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string}
	 */
	public static function process( string $method, array $params ): array {
		if ( self::limited() ) {
			return self::page( 429, 'limited', __( 'Too many attempts', 'mcp-ai-agent' ), __( 'Wait a few minutes, then open the link from the email again.', 'mcp-ai-agent' ) );
		}
		$token = isset( $params['k'] ) && is_string( $params['k'] ) ? sanitize_text_field( $params['k'] ) : '';
		$link  = Links::check( $token );
		Guard::expire_stale();
		$row = null !== $link ? Guard::get_approval( (int) $link['approval_id'] ) : null;
		if ( null === $link || null === $row ) {
			return self::invalid();
		}
		if ( Guard::STATUS_PENDING !== $row['status'] ) {
			$states = array(
				Guard::STATUS_APPROVED => __( 'This change was already approved.', 'mcp-ai-agent' ),
				Guard::STATUS_EXECUTED => __( 'This change was already approved and has run.', 'mcp-ai-agent' ),
				Guard::STATUS_REJECTED => __( 'This change was already rejected.', 'mcp-ai-agent' ),
				Guard::STATUS_EXPIRED  => __( 'This request expired before anyone decided it. The agent can ask again.', 'mcp-ai-agent' ),
			);
			return self::page( 200, 'decided', __( 'Already decided', 'mcp-ai-agent' ), $states[ (string) $row['status'] ] ?? $states[ Guard::STATUS_EXPIRED ], $row );
		}

		$user_id = (int) $link['user_id'];
		$action  = (string) $link['action'];
		$allowed = Mailer::enabled() && Mailer::is_approver( (string) $link['recipient'], $user_id ) && in_array( $action, Mailer::actions_for( $row, $user_id ), true );
		if ( ! $allowed ) {
			$page         = self::page( 403, 'refused', __( 'Sign in to decide this change', 'mcp-ai-agent' ), __( 'This change has to be approved by a site administrator signed in to WordPress.', 'mcp-ai-agent' ), $row );
			$page['link'] = $user_id > 0 ? Mailer::screen_url( (int) $row['id'] ) : '';
			return $page;
		}

		$labels = array(
			Links::APPROVE         => __( 'Approve this change', 'mcp-ai-agent' ),
			Links::APPROVE_SESSION => __( 'Approve all low-risk edits for this session', 'mcp-ai-agent' ),
			Links::REJECT          => __( 'Reject this change', 'mcp-ai-agent' ),
		);
		if ( 'POST' !== $method ) {
			$messages = array(
				Links::APPROVE         => __( 'Approve this change once? The agent can then repeat the call and it will run one time.', 'mcp-ai-agent' ),
				Links::APPROVE_SESSION => sprintf(
					/* translators: 1: number of changes, 2: time span such as "2 hours" */
					__( 'Approve all low-risk edits for the rest of this agent session? Up to %1$d non-destructive changes to drafts, fields, terms, menus and similar, within %2$s, will run without asking. Deleting, publishing, live edits and store changes still ask each time.', 'mcp-ai-agent' ),
					Grants::session_writes(),
					human_time_diff( 0, Grants::session_ttl() )
				),
				Links::REJECT          => __( 'Reject this change? The agent is told it was refused.', 'mcp-ai-agent' ),
			);
			$page         = self::page( 200, 'confirm', __( 'Confirm your decision', 'mcp-ai-agent' ), $messages[ $action ], $row );
			$page['form'] = array(
				'k'        => $token,
				'decision' => $action,
				'nonce'    => wp_create_nonce( self::nonce_action( (int) $link['id'] ) ),
				'label'    => $labels[ $action ],
			);
			return $page;
		}

		$decision = isset( $params['decision'] ) && is_string( $params['decision'] ) ? sanitize_key( $params['decision'] ) : '';
		if ( null === Links::check( $token, $decision ) ) {
			return self::invalid();
		}
		$nonce = isset( $params['_wpnonce'] ) && is_string( $params['_wpnonce'] ) ? sanitize_text_field( $params['_wpnonce'] ) : '';
		if ( ! wp_verify_nonce( $nonce, self::nonce_action( (int) $link['id'] ) ) ) {
			return self::page( 403, 'nonce', __( 'Open the link again', 'mcp-ai-agent' ), __( 'This page has expired. Open the link from the email again to decide.', 'mcp-ai-agent' ) );
		}
		if ( ! Links::consume( (int) $link['id'] ) ) {
			return self::invalid();
		}
		$status = Links::REJECT === $action ? Guard::STATUS_REJECTED : Guard::STATUS_APPROVED;
		$scope  = Links::APPROVE_SESSION === $action ? Guard::SCOPE_SESSION : Guard::SCOPE_ONCE;
		$ok     = Guard::decide_by_link( (int) $row['id'], $status, $scope, $user_id, (string) $link['recipient'] );
		Links::retire( (int) $row['id'] );
		if ( ! $ok ) {
			return self::page( 200, 'decided', __( 'Already decided', 'mcp-ai-agent' ), __( 'Someone decided this change before you did.', 'mcp-ai-agent' ), Guard::get_approval( (int) $row['id'] ) );
		}
		$done = array(
			Links::APPROVE         => __( 'Approved. The agent can now repeat the call and it will run once.', 'mcp-ai-agent' ),
			Links::APPROVE_SESSION => __( 'Approved, along with the rest of this session\'s low-risk edits.', 'mcp-ai-agent' ),
			Links::REJECT          => __( 'Rejected. The change will not run.', 'mcp-ai-agent' ),
		);
		return self::page( 200, 'done', __( 'Done', 'mcp-ai-agent' ), $done[ $action ], Guard::get_approval( (int) $row['id'] ) );
	}

	/**
	 * @param array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string} $page
	 */
	public static function render( array $page ): string {
		$site = (string) get_bloginfo( 'name' );
		$out  = '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="utf-8">';
		$out .= '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">';
		$out .= '<title>' . esc_html( $page['title'] . ' | ' . $site ) . '</title>';
		$out .= '<style>body{margin:0;background:#f0f0f1;color:#1d2327;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}main{max-width:560px;margin:40px auto;padding:24px;background:#fff;border:1px solid #c3c4c7}h1{font-size:22px;margin:0 0 12px}dl{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:4px 12px;margin:16px 0}dt{font-weight:600}dd{margin:0;overflow-wrap:anywhere}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#f6f7f7;padding:8px;font-size:13px}button,.button{display:inline-block;padding:10px 16px;font-size:15px;border:0;border-radius:3px;background:#2271b1;color:#fff;text-decoration:none;cursor:pointer}.muted{color:#646970;font-size:13px}@media (max-width:600px){body{background:#fff}main{margin:0;border:0}dl{grid-template-columns:1fr}}</style>';
		$out .= '</head><body><main>';
		$out .= '<p class="muted">' . esc_html( $site ) . '</p>';
		$out .= '<h1>' . esc_html( $page['title'] ) . '</h1>';
		$out .= '<p>' . esc_html( $page['message'] ) . '</p>';
		if ( null !== $page['approval'] ) {
			$row     = $page['approval'];
			$out    .= '<dl><dt>' . esc_html__( 'Tool', 'mcp-ai-agent' ) . '</dt><dd>' . wp_kses_post( Screens::tool_html( (string) $row['ability'] ) ) . '</dd>';
			$out    .= '<dt>' . esc_html__( 'Connection', 'mcp-ai-agent' ) . '</dt><dd>' . esc_html( Mailer::connection( $row ) ) . '</dd>';
			$out    .= '<dt>' . esc_html__( 'Risk', 'mcp-ai-agent' ) . '</dt><dd>' . esc_html( Tier::label( Mailer::tier( $row ) ) ) . '</dd></dl>';
			$preview = 'confirm' === $page['state'] ? Mailer::preview_text( $row ) : '';
			if ( '' !== $preview ) {
				$out .= '<pre>' . esc_html( $preview ) . '</pre>';
			}
		}
		if ( null !== $page['form'] ) {
			$form = $page['form'];
			$out .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$out .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
			$out .= '<input type="hidden" name="k" value="' . esc_attr( $form['k'] ) . '">';
			$out .= '<input type="hidden" name="decision" value="' . esc_attr( $form['decision'] ) . '">';
			$out .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( $form['nonce'] ) . '">';
			$out .= '<button type="submit">' . esc_html( $form['label'] ) . '</button></form>';
		}
		if ( '' !== $page['link'] ) {
			$out .= '<p><a class="button" href="' . esc_url( $page['link'] ) . '">' . esc_html__( 'Review in WordPress', 'mcp-ai-agent' ) . '</a></p>';
		}
		$out .= '</main></body></html>';
		return $out;
	}

	private static function nonce_action( int $link_id ): string {
		return self::ACTION . '_' . $link_id;
	}

	/**
	 * @return array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string}
	 */
	private static function invalid(): array {
		return self::page( 403, 'invalid', __( 'This link can\'t be used', 'mcp-ai-agent' ), __( 'Approval links work once and expire with the request. If the change still needs a decision, use a newer email or the Approvals screen in WordPress.', 'mcp-ai-agent' ) );
	}

	/**
	 * @param array<string,mixed>|null $approval
	 * @return array{code:int,state:string,title:string,message:string,approval:?array<string,mixed>,form:?array<string,string>,link:string}
	 */
	private static function page( int $code, string $state, string $title, string $message, ?array $approval = null ): array {
		return array(
			'code'     => $code,
			'state'    => $state,
			'title'    => $title,
			'message'  => $message,
			'approval' => $approval,
			'form'     => null,
			'link'     => '',
		);
	}

	/**
	 * Counts every token check from one address; past the limit nothing is
	 * looked up until the window ends.
	 */
	private static function limited(): bool {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$max   = max( 1, (int) apply_filters( 'mcpaa_approval_link_rate', 30 ) );
		$key   = 'mcpaa_link_rl_' . md5( $ip ) . '_' . (int) floor( time() / self::RATE_WINDOW );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, self::RATE_WINDOW );
		return $count > $max;
	}
}
