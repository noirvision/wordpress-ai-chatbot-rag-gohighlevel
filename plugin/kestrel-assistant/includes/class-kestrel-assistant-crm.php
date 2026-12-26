<?php
/**
 * The three steps of a request in the CRM (HighLevel): contact, deal, note.
 *
 * - A contact is looked up by its phone number first. A contact that exists is
 *   never changed: not its name, not its email, not its tags. The upsert address
 *   and the PUT and PATCH methods are not used anywhere in this class.
 * - A deal is created only when the contact has none in the pipeline.
 * - The token comes from the KESTREL_GHL_TOKEN constant of the server. The ids of
 *   the pipeline and of the stage are found by their names and kept in an option.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_CRM {

	const BASE    = 'https://services.leadconnectorhq.com';
	const VERSION = 'v4';

	const PIPELINE = 'Inspections';
	const STAGE    = 'Website Lead';

	const SOURCE     = 'Website';
	const URGENT_TAG = 'urgent';

	/** Option with the ids found in the CRM: pipeline, stage, location. */
	const OPTION = 'kestrel_assistant_crm';

	/**
	 * @param array<string,scalar>     $query
	 * @param array<string,mixed>|null $body
	 * @return array{kind:string,code:int,data:mixed,raw:string,error:string}
	 */
	private static function call( string $method, string $path, array $query, ?array $body ): array {
		$token = defined( 'KESTREL_GHL_TOKEN' ) ? (string) KESTREL_GHL_TOKEN : '';
		if ( '' === $token ) {
			return array( 'kind' => 'refused', 'code' => 0, 'data' => null, 'raw' => '', 'error' => 'The CRM token is not set on the server.' );
		}
		$url = self::BASE . $path;
		if ( $query ) {
			// RFC 3986 turns the "+" of a phone number into %2B.
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		return Kestrel_Assistant_Outbound::request(
			$method,
			$url,
			array(
				'Authorization' => 'Bearer ' . $token,
				'Version'       => self::VERSION,
				'Accept'        => 'application/json',
			),
			$body
		);
	}

	/** @return array{pipeline_id:string,stage_id:string,location_id:string} */
	public static function config(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( array( 'pipeline_id', 'stage_id', 'location_id' ) as $key ) {
			$out[ $key ] = isset( $saved[ $key ] ) && is_string( $saved[ $key ] ) ? $saved[ $key ] : '';
		}
		return $out;
	}

	private static function save( array $values ): void {
		update_option( self::OPTION, array_merge( self::config(), $values ), false );
	}

	/**
	 * Finds the pipeline and the stage by their names and keeps their ids.
	 *
	 * @return array{kind:string,pipeline:bool,stage:bool,error:string}
	 */
	public static function setup(): array {
		$r   = self::call( 'GET', '/opportunities/pipelines', array(), null );
		$out = array( 'kind' => $r['kind'], 'pipeline' => false, 'stage' => false, 'error' => $r['error'] );
		if ( 'ok' !== $r['kind'] ) {
			return $out;
		}
		$found = array( 'pipeline_id' => '', 'stage_id' => '' );
		foreach ( (array) ( $r['data']['pipelines'] ?? array() ) as $pipeline ) {
			if ( ! is_array( $pipeline ) || self::PIPELINE !== ( $pipeline['name'] ?? null ) || ! is_string( $pipeline['id'] ?? null ) ) {
				continue;
			}
			$found['pipeline_id'] = $pipeline['id'];
			if ( is_string( $pipeline['locationId'] ?? null ) && '' !== $pipeline['locationId'] ) {
				$found['location_id'] = $pipeline['locationId'];
			}
			foreach ( (array) ( $pipeline['stages'] ?? array() ) as $stage ) {
				if ( is_array( $stage ) && self::STAGE === ( $stage['name'] ?? null ) && is_string( $stage['id'] ?? null ) ) {
					$found['stage_id'] = $stage['id'];
				}
			}
			break;
		}
		self::save( $found );
		$out['pipeline'] = '' !== $found['pipeline_id'];
		$out['stage']    = '' !== $found['stage_id'];
		return $out;
	}

	/** Keeps the id of the location the first time a contact shows it: the link in Slack needs it. */
	private static function remember_location( $contact ): void {
		if ( is_array( $contact ) && is_string( $contact['locationId'] ?? null ) && '' !== $contact['locationId'] && '' === self::config()['location_id'] ) {
			self::save( array( 'location_id' => $contact['locationId'] ) );
		}
	}

	/** The address of a contact in the CRM, or '' when it cannot be built. */
	public static function contact_url( string $contact_id ): string {
		$location = self::config()['location_id'];
		if ( '' === $contact_id || '' === $location ) {
			return '';
		}
		return 'https://app.gohighlevel.com/v2/location/' . rawurlencode( $location ) . '/contacts/detail/' . rawurlencode( $contact_id );
	}

	/** The id kept in the result of a step: "created <id>" or "found <id>". */
	public static function result_id( string $result ): string {
		return preg_match( '/^(?:created|found) (\S+)$/', $result, $m ) ? $m[1] : '';
	}

	/** The first value stored under a key anywhere in a decoded reply. */
	private static function find_key( $data, string $key ): string {
		if ( ! is_array( $data ) ) {
			return '';
		}
		if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && '' !== $data[ $key ] ) {
			return $data[ $key ];
		}
		foreach ( $data as $value ) {
			$found = self::find_key( $value, $key );
			if ( '' !== $found ) {
				return $found;
			}
		}
		return '';
	}

	/** @return array{kind:string,result:string,error:string} */
	private static function pass( array $r ): array {
		return Kestrel_Assistant_Outbound::outcome( $r['kind'], '', $r['error'] );
	}

	/**
	 * Step "contact": find by phone, create only when there is none.
	 *
	 * @param array<string,mixed> $lead
	 * @return array{kind:string,result:string,error:string}
	 */
	public static function contact( array $lead ): array {
		$found = self::call( 'GET', '/contacts/search/duplicate', array( 'number' => (string) $lead['phone'] ), null );
		if ( 'ok' !== $found['kind'] ) {
			return self::pass( $found );
		}
		$contact = $found['data']['contact'] ?? null;
		if ( is_array( $contact ) && is_string( $contact['id'] ?? null ) && '' !== $contact['id'] ) {
			self::remember_location( $contact );
			return Kestrel_Assistant_Outbound::outcome( 'ok', 'found ' . $contact['id'] );
		}

		$name  = trim( (string) $lead['name'] );
		$space = strpos( $name, ' ' );
		$body  = array(
			'firstName' => false === $space ? $name : substr( $name, 0, $space ),
			'phone'     => (string) $lead['phone'],
			'source'    => self::SOURCE,
			'tags'      => (int) $lead['urgent'] ? array( Kestrel_Assistant_Leads::tag(), self::URGENT_TAG ) : array( Kestrel_Assistant_Leads::tag() ),
		);
		if ( false !== $space ) {
			$body['lastName'] = trim( substr( $name, $space + 1 ) );
		}
		if ( '' !== (string) $lead['email'] ) {
			$body['email'] = (string) $lead['email'];
		}
		$created = self::call( 'POST', '/contacts', array(), $body );
		if ( 'ok' === $created['kind'] ) {
			$new = $created['data']['contact'] ?? null;
			if ( is_array( $new ) && is_string( $new['id'] ?? null ) && '' !== $new['id'] ) {
				self::remember_location( $new );
				return Kestrel_Assistant_Outbound::outcome( 'ok', 'created ' . $new['id'] );
			}
			// Accepted, but the reply names no contact: the next attempt finds it by phone.
			return Kestrel_Assistant_Outbound::outcome( 'no_answer', '', 'The CRM accepted the contact but its reply has no id.' );
		}
		if ( 'refused' === $created['kind'] && 400 === $created['code'] ) {
			// "Such a contact already exists": the refusal names it. Not an error.
			$existing = self::find_key( $created['data'], 'contactId' );
			if ( '' !== $existing ) {
				return Kestrel_Assistant_Outbound::outcome( 'ok', 'found ' . $existing );
			}
		}
		return self::pass( $created );
	}

	/**
	 * Step "deal": one deal per contact in the pipeline.
	 *
	 * @param array<string,mixed> $lead
	 * @return array{kind:string,result:string,error:string}
	 */
	public static function deal( array $lead, string $contact_id ): array {
		if ( '' === $contact_id ) {
			return Kestrel_Assistant_Outbound::outcome( 'refused', '', 'The contact of this request is not known.' );
		}
		$config = self::config();
		if ( '' === $config['pipeline_id'] || '' === $config['stage_id'] ) {
			$setup = self::setup();
			if ( 'ok' !== $setup['kind'] ) {
				return Kestrel_Assistant_Outbound::outcome( $setup['kind'], '', $setup['error'] );
			}
			$config = self::config();
			if ( '' === $config['pipeline_id'] || '' === $config['stage_id'] ) {
				return Kestrel_Assistant_Outbound::outcome( 'refused', '', sprintf( 'The pipeline "%s" or its stage "%s" was not found in the CRM.', self::PIPELINE, self::STAGE ) );
			}
		}

		$found = self::call(
			'GET',
			'/opportunities/search',
			array( 'pipelineId' => $config['pipeline_id'], 'contactId' => $contact_id, 'status' => 'all', 'limit' => 20 ),
			null
		);
		if ( 'ok' !== $found['kind'] ) {
			return self::pass( $found );
		}
		foreach ( (array) ( $found['data']['opportunities'] ?? array() ) as $deal ) {
			if ( ! is_array( $deal ) || ! is_string( $deal['id'] ?? null ) ) {
				continue;
			}
			// Only a deal of this very contact counts, whatever the search returned.
			$owner = $deal['contactId'] ?? ( $deal['contact']['id'] ?? '' );
			if ( $owner === $contact_id ) {
				return Kestrel_Assistant_Outbound::outcome( 'ok', 'found ' . $deal['id'] );
			}
		}

		$created = self::call(
			'POST',
			'/opportunities/',
			array(),
			array(
				'pipelineId'      => $config['pipeline_id'],
				'pipelineStageId' => $config['stage_id'],
				'name'            => trim( (string) $lead['name'] ) . ' — ' . (string) $lead['topic'],
				'status'          => 'open',
				'contactId'       => $contact_id,
			)
		);
		if ( 'ok' !== $created['kind'] ) {
			return self::pass( $created );
		}
		$id = $created['data']['opportunity']['id'] ?? ( $created['data']['id'] ?? '' );
		if ( ! is_string( $id ) || '' === $id ) {
			return Kestrel_Assistant_Outbound::outcome( 'no_answer', '', 'The CRM accepted the deal but its reply has no id.' );
		}
		return Kestrel_Assistant_Outbound::outcome( 'ok', 'created ' . $id );
	}

	/**
	 * Step "note": one note on the contact.
	 *
	 * @return array{kind:string,result:string,error:string}
	 */
	public static function note( string $contact_id, string $text ): array {
		if ( '' === $contact_id ) {
			return Kestrel_Assistant_Outbound::outcome( 'refused', '', 'The contact of this request is not known.' );
		}
		$created = self::call(
			'POST',
			'/notes/',
			array(),
			array(
				'body'      => $text,
				'relations' => array( array( 'objectKey' => 'contact', 'recordId' => $contact_id ) ),
			)
		);
		if ( 'ok' !== $created['kind'] ) {
			return self::pass( $created );
		}
		$id = $created['data']['note']['id'] ?? ( $created['data']['id'] ?? '' );
		return Kestrel_Assistant_Outbound::outcome( 'ok', is_string( $id ) && '' !== $id ? 'created ' . $id : 'created' );
	}
}
