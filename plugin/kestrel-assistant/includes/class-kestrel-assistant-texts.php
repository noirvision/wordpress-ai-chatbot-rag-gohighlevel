<?php
/**
 * Ready-made texts of the chat. The visitor sees these, not the words of the model,
 * for every reply that is not an answer from the pages.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Texts {

	const OPTION = 'kestrel_assistant_texts';

	/** @return array<string,string> */
	public static function defaults(): array {
		return array(
			'greeting'       => 'Hi, I\'m Nora, the virtual assistant for Kestrel Ridge Roofing. Ask me about our services, service area or inspections.',
			'no_answer'      => 'I don\'t have that information. I can pass your question to our office — would you like to leave your details?',
			'off_topic'      => 'I can only help with questions about Kestrel Ridge Roofing and our roofing services.',
			'lead'           => 'I\'ll pass this to our office so a person can get back to you. Please leave your details below.',
			'urgent'         => 'Please stay away from the wet ceiling and anything electrical. Leave your details below and mark the request as urgent so our office sees it first. I can\'t promise an arrival time.',
			'out_of_zone'    => 'Sorry, we don\'t serve that ZIP code. We work in Fort Collins, Loveland, Timnath, Wellington and Laporte.',
			'form_ok'        => 'Thanks — your request is in. Our office will call you during business hours, Monday to Friday, 8 to 5.',
			'phone_invalid'  => 'Please enter a 10-digit US phone number.',
			'dialog_limit'   => 'We\'ve covered a lot. To continue, please leave your details and our office will follow up.',
			'three_refusals' => 'I can\'t help with that here. This chat is now closed.',
			'busy'           => 'I\'m getting a lot of questions right now. Please try again in a moment or leave your details.',
			'capped'         => 'Chat is unavailable right now. Please leave your details and our office will get back to you.',
			'model_down'     => 'I couldn\'t get an answer just now. Please try again or leave your details.',
			'too_long'       => 'Please keep your question under 500 characters.',
		);
	}

	/** The text for a key: the saved one if there is one, else the default. */
	public static function get( string $key ): string {
		$defaults = self::defaults();
		if ( ! isset( $defaults[ $key ] ) ) {
			return '';
		}
		$saved = get_option( self::OPTION, array() );
		if ( is_array( $saved ) && isset( $saved[ $key ] ) && is_string( $saved[ $key ] ) && '' !== trim( $saved[ $key ] ) ) {
			return $saved[ $key ];
		}
		return $defaults[ $key ];
	}

	/** @return array<string,string> */
	public static function all(): array {
		$out = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			$out[ $key ] = self::get( $key );
		}
		return $out;
	}
}
