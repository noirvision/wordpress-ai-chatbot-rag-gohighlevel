<?php
/**
 * The two outside calls of the chat, both through the AI Client of WordPress core:
 * embeddings (Google) and the answer (Anthropic).
 *
 * Keys are read by the AI Client itself from the constants GOOGLE_API_KEY and
 * ANTHROPIC_API_KEY. This class never touches them.
 */

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Messages\DTO\UserMessage;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_AI {

	const MODEL_PROVIDER = 'anthropic';
	const MODEL_ID       = 'claude-haiku-5-5';
	const MODEL_TIMEOUT  = 15.0;
	const MAX_TOKENS     = 300;

	const EMBEDDING_PROVIDER      = 'google';
	const EMBEDDING_MODEL         = 'gemini-embedding-001';
	const EMBEDDING_TIMEOUT       = 8.0;
	const EMBEDDING_INDEX_TIMEOUT = 20.0;
	const EMBEDDING_HOST          = 'generativelanguage.googleapis.com';

	const OPTION_TASK_TYPES = 'kestrel_assistant_task_types';

	/** @var int|null HTTP status of the last answer from a provider. */
	public static $last_status = null;

	/** @var bool */
	private static $hooked = false;

	public static function hook(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'http_api_curl', array( __CLASS__, 'force_ipv4' ), 10, 3 );
		add_filter( 'http_response', array( __CLASS__, 'note_status' ), 10, 3 );
	}

	/**
	 * The Gemini API refuses the IPv6 address of some servers ("User location is not
	 * supported"), while the same key works over IPv4. Requests to it go over IPv4.
	 */
	public static function force_ipv4( $handle, $parsed_args, $url ): void {
		if ( self::EMBEDDING_HOST === wp_parse_url( (string) $url, PHP_URL_HOST ) ) {
			curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/** Remembers the status code of a provider's answer. Nothing else of the answer is kept. */
	public static function note_status( $response, $parsed_args, $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( is_array( $response ) && ( 'api.anthropic.com' === $host || self::EMBEDDING_HOST === $host ) ) {
			self::$last_status = (int) wp_remote_retrieve_response_code( $response );
		}
		return $response;
	}

	/* ---------- embeddings ---------- */

	public static function task_types_on(): bool {
		return '1' === (string) get_option( self::OPTION_TASK_TYPES, '' );
	}

	/**
	 * Names what produced a stored vector. Vectors made with and without task types
	 * are not comparable, so the setting is part of the name.
	 */
	public static function embedding_signature( ?bool $task_types = null ): string {
		$task_types = null === $task_types ? self::task_types_on() : $task_types;
		return self::EMBEDDING_MODEL . ( $task_types ? '+task' : '' );
	}

	/**
	 * Turns texts into vectors with one call to the AI Client (the provider sends up to
	 * 100 texts per request).
	 *
	 * @param string[] $texts
	 * @param string   $kind    'document' for fragments, 'query' for questions.
	 * @return array{ok:bool,vectors:array<int,float[]>,seconds:float,error:string,status:?int}
	 */
	public static function embed( array $texts, string $kind, ?float $timeout = null, ?bool $task_types = null ): array {
		self::hook();
		$out = array( 'ok' => false, 'vectors' => array(), 'seconds' => 0.0, 'error' => '', 'status' => null );
		$texts = array_values( $texts );
		if ( ! $texts ) {
			$out['ok'] = true;
			return $out;
		}
		if ( ! function_exists( 'wp_ai_client_embedding' ) ) {
			$out['error'] = 'no_ai_client';
			return $out;
		}
		$task_types = null === $task_types ? self::task_types_on() : $task_types;
		$timeout    = null === $timeout ? self::EMBEDDING_TIMEOUT : $timeout;

		self::$last_status = null;
		$t0                = microtime( true );
		try {
			$builder = wp_ai_client_embedding( $texts )->using_provider_model( self::EMBEDDING_PROVIDER, self::EMBEDDING_MODEL );
			if ( $task_types ) {
				$builder = $builder->using_model_config(
					ModelConfig::fromArray( array( 'customOptions' => array( 'taskType' => 'query' === $kind ? 'RETRIEVAL_QUERY' : 'RETRIEVAL_DOCUMENT' ) ) )
				);
			}
			$builder = $builder->using_request_options( RequestOptions::fromArray( array( RequestOptions::KEY_TIMEOUT => $timeout ) ) );
			$result  = $builder->generate_embedding_result();
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'kestrel_assistant_exception', get_class( $e ) );
		}
		$out['seconds'] = microtime( true ) - $t0;
		$out['status']  = self::$last_status;
		Kestrel_Assistant_Usage::add_embedding_call( $texts );

		if ( is_wp_error( $result ) ) {
			$out['error'] = $result->get_error_code();
			return $out;
		}
		foreach ( $result->getEmbeddings() as $embedding ) {
			$out['vectors'][] = array_map( 'floatval', $embedding->getValues() );
		}
		if ( count( $out['vectors'] ) !== count( $texts ) ) {
			$out['vectors'] = array();
			$out['error']   = 'embedding_count_mismatch';
			return $out;
		}
		$out['ok'] = true;
		return $out;
	}

	/* ---------- the answer ---------- */

	/**
	 * The shape every reply of the model must have.
	 */
	public static function reply_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'type'      => array(
					'type' => 'string',
					'enum' => Kestrel_Assistant_Guard::TYPES,
				),
				'text'      => array( 'type' => 'string' ),
				'fragments' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
			),
			'required'             => array( 'type', 'text', 'fragments' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * One request to the model.
	 *
	 * @param string                                  $system   System instruction with the fragments.
	 * @param array<int,array{role:string,text:string}> $history  Earlier turns, oldest first.
	 * @param string                                  $question The visitor's message.
	 * @return array{ok:bool,text:string,input_tokens:int,output_tokens:int,seconds:float,error:string,status:?int}
	 */
	public static function reply( string $system, array $history, string $question ): array {
		self::hook();
		$out = array( 'ok' => false, 'text' => '', 'input_tokens' => 0, 'output_tokens' => 0, 'seconds' => 0.0, 'error' => '', 'status' => null );
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			$out['error'] = 'no_ai_client';
			return $out;
		}

		self::$last_status = null;
		$t0                = microtime( true );
		$sent              = false;
		try {
			// The model is named exactly. using_model_preference() would silently fall back to
			// another model when the name is not in the provider's list.
			$model   = AiClient::defaultRegistry()->getProviderModel( self::MODEL_PROVIDER, self::MODEL_ID );
			$builder = wp_ai_client_prompt( $question )
				->using_model( $model )
				->using_system_instruction( $system )
				->using_max_tokens( self::MAX_TOKENS );

			$messages = array();
			foreach ( $history as $turn ) {
				$part       = array( new MessagePart( (string) $turn['text'] ) );
				$messages[] = 'user' === $turn['role'] ? new UserMessage( $part ) : new ModelMessage( $part );
			}
			if ( $messages ) {
				$builder = $builder->with_history( ...$messages );
			}

			$builder = $builder->as_json_response( self::reply_schema() );
			// Thinking is switched off: its tokens would count against max_tokens, and a reply
			// cut at the limit comes back as an error with no text.
			$builder = $builder->using_model_config( ModelConfig::fromArray( array( 'customOptions' => array( 'thinking' => array( 'type' => 'disabled' ) ) ) ) );
			$builder = $builder->using_request_options( RequestOptions::fromArray( array( RequestOptions::KEY_TIMEOUT => self::MODEL_TIMEOUT ) ) );

			$sent   = true;
			$result = $builder->generate_text_result();
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'kestrel_assistant_exception', get_class( $e ) );
		}
		$out['seconds'] = microtime( true ) - $t0;
		$out['status']  = self::$last_status;

		if ( is_wp_error( $result ) ) {
			$out['error'] = $result->get_error_code();
			if ( $sent ) {
				Kestrel_Assistant_Usage::add_model_call( 0, 0 );
			}
			return $out;
		}

		try {
			$usage                = $result->getTokenUsage();
			$out['input_tokens']  = (int) $usage->getPromptTokens();
			$out['output_tokens'] = (int) $usage->getCompletionTokens();
			$out['text']          = (string) $result->toText();
			$out['ok']            = true;
		} catch ( Throwable $e ) {
			$out['error'] = 'kestrel_assistant_exception';
		}
		Kestrel_Assistant_Usage::add_model_call( $out['input_tokens'], $out['output_tokens'] );
		return $out;
	}
}
