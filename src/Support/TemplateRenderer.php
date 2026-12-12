<?php
/**
 * Plain-text SMS template rendering.
 *
 * @package Ewa\SmsPlusReminder
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Support;

/**
 * Renders SMS templates using order, customer, store, and shipment details.
 */
final class TemplateRenderer {

	/**
	 * Supported context keys.
	 *
	 * @var list<string>
	 */
	private const PLACEHOLDERS = [
		'order_number',
		'order_status',
		'items',
		'tracking_number',
		'courier_name',
		'customer_name',
		'first_name',
		'site_name',
		'total',
		'days_waiting',
		'pickup_location',
	];

	/**
	 * Renders the template and optionally transliterates the completed message.
	 *
	 * @param string               $template      SMS template.
	 * @param array<string, mixed> $context       Values keyed by placeholder name without braces.
	 * @param bool                 $transliterate Whether to convert Bulgarian text to Latin letters.
	 * @return string Plain-text SMS message.
	 */
	public static function render( string $template, array $context, bool $transliterate = false ): string {
		$replacements = [];
		foreach ( self::PLACEHOLDERS as $name ) {
			$value                             = $context[ $name ] ?? null;
			$replacements[ '{' . $name . '}' ] = is_string( $value ) || is_int( $value ) || is_float( $value )
				? self::plain_text( (string) $value )
				: '';
		}

		$message = strtr( self::plain_text( $template ), $replacements );
		$message = preg_replace( '/\h+/u', ' ', $message ) ?? $message;
		$message = preg_replace( '/^ +| +(?=\r?$)/m', '', $message ) ?? $message;

		return $transliterate ? Transliterator::to_latin( $message ) : $message;
	}

	/**
	 * Removes literal and entity-encoded HTML from a template or value.
	 *
	 * @param string $text Template or placeholder value.
	 * @return string Plain-text content.
	 */
	private static function plain_text( string $text ): string {
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return wp_strip_all_tags( $text );
	}
}
