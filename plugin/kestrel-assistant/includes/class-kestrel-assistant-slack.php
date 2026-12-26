<?php
/**
 * Messages to the owner in Slack, through the incoming webhook of the site.
 *
 * The address of the webhook comes from the KESTREL_SLACK_WEBHOOK_URL constant of
 * the server. Everything a visitor typed is escaped before it goes into a message.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Slack {

	/**
	 * Slack reads "&", "<" and ">" as control characters: a visitor's "<!channel>"
	 * or "<https://…|label>" must arrive as plain text.
	 */
	public static function escape( string $text ): string {
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), trim( $text ) );
	}

	/**
	 * The message about a new request.
	 *
	 * @param array<string,mixed> $lead
	 * @param string              $contact_url The address of the contact in the CRM, '' when it is not created yet.
	 */
	public static function lead_text( array $lead, string $contact_url ): string {
		$lines = array(
			( (int) $lead['urgent'] ? '*URGENT* — new website request' : 'New website request' ) . ' (' . ( 'chat' === $lead['source'] ? 'chat' : 'contact form' ) . ')',
			'Name: ' . self::escape( (string) $lead['name'] ),
			'Phone: ' . self::escape( (string) $lead['phone'] ),
			'ZIP code: ' . self::escape( (string) $lead['zip'] ),
			'Topic: ' . self::escape( (string) $lead['topic'] ),
		);
		if ( '' !== $contact_url ) {
			$lines[] = '<' . $contact_url . '|Open the contact in the CRM>';
		}
		return implode( "\n", $lines );
	}

	/**
	 * The message about a step that failed for good.
	 *
	 * @param array<string,mixed> $lead
	 */
	public static function failure_text( array $lead, string $step ): string {
		return implode(
			"\n",
			array(
				'Website request was not delivered: the step "' . self::escape( $step ) . '" failed after ' . Kestrel_Assistant_Queue::MAX_ATTEMPTS . ' attempts.',
				'Request ' . (int) $lead['id'] . ': ' . self::escape( (string) $lead['name'] ) . ', ' . self::escape( (string) $lead['phone'] ),
				'The request is stored on the site. Open the Assistant page of the dashboard to see the error and to retry.',
			)
		);
	}

	/** @return array{kind:string,result:string,error:string} */
	public static function send( string $text ): array {
		$url = defined( 'KESTREL_SLACK_WEBHOOK_URL' ) ? (string) KESTREL_SLACK_WEBHOOK_URL : '';
		if ( '' === $url || 'hooks.slack.com' !== wp_parse_url( $url, PHP_URL_HOST ) || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return Kestrel_Assistant_Outbound::outcome( 'refused', '', 'The Slack webhook is not set on the server.' );
		}
		$sent = Kestrel_Assistant_Outbound::request(
			'POST',
			$url,
			array(),
			array( 'text' => $text, 'unfurl_links' => false, 'unfurl_media' => false )
		);
		return Kestrel_Assistant_Outbound::outcome( $sent['kind'], '', $sent['error'] );
	}
}
