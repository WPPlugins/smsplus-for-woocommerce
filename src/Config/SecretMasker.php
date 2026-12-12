<?php
/**
 * Secret masking and safe update resolution helpers.
 *
 * @package Ewa\SmsPlusReminder\Config
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Config;

/**
 * Masks secret credentials for display and preserves stored secrets across masked or blank form submissions.
 */
final class SecretMasker {

	/**
	 * Masking bullet sequence shown in admin inputs and diagnostic output.
	 */
	private const MASK_TOKEN = '••••';

	/**
	 * Mask a secret credential while preserving at most a short prefix and trailing suffix.
	 *
	 * @param string $secret Raw stored secret.
	 * @return string Masked representation or empty string when unset.
	 */
	public static function mask( string $secret ): string {
		if ( '' === $secret ) {
			return '';
		}

		$length = mb_strlen( $secret, 'UTF-8' );
		if ( $length <= 4 ) {
			return self::MASK_TOKEN;
		}

		if (
			1 === preg_match( '/^([A-Za-z0-9]{1,2}_)/', $secret, $matches )
			&& $length >= ( mb_strlen( $matches[1], 'UTF-8' ) + 6 )
		) {
			return $matches[1] . self::MASK_TOKEN . mb_substr( $secret, -4, null, 'UTF-8' );
		}

		if ( $length <= 7 ) {
			return self::MASK_TOKEN . mb_substr( $secret, -2, null, 'UTF-8' );
		}

		return self::MASK_TOKEN . mb_substr( $secret, -4, null, 'UTF-8' );
	}

	/**
	 * Determine whether a submitted value is already a masked placeholder.
	 *
	 * @param string $value Submitted field value.
	 * @return bool
	 */
	public static function is_masked( string $value ): bool {
		return str_contains( $value, self::MASK_TOKEN );
	}

	/**
	 * Resolve the stored secret value when settings are saved.
	 *
	 * @param string $submitted Submitted input value.
	 * @param string $existing  Previously stored raw secret.
	 * @param bool   $clear     Whether an explicit clear action was requested.
	 * @return string
	 */
	public static function resolve_updated_secret( string $submitted, string $existing, bool $clear = false ): string {
		if ( $clear ) {
			return '';
		}

		$cleaned = preg_replace( '/[\x00-\x1F\x7F]/u', '', trim( $submitted ) );
		$cleaned = is_string( $cleaned ) ? $cleaned : '';

		if ( '' === $cleaned || self::is_masked( $cleaned ) ) {
			return $existing;
		}

		return $cleaned;
	}
}
