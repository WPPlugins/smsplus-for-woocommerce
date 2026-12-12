<?php
/**
 * Bulgarian SMS transliteration.
 *
 * @package Ewa\SmsPlusReminder
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Support;

/**
 * Converts Bulgarian text to Latin letters while retaining URLs and placeholders.
 */
final class Transliterator {
	/**
	 * Bulgarian Cyrillic letters and the number sign.
	 *
	 * @var array<string, string>
	 */
	private const LATIN = [
		"и\u{0306}" => 'y',
		"и\u{0300}" => 'i',
		"И\u{0306}" => 'Y',
		"И\u{0300}" => 'I',
		'а'         => 'a',
		'б'         => 'b',
		'в'         => 'v',
		'г'         => 'g',
		'д'         => 'd',
		'е'         => 'e',
		'ж'         => 'zh',
		'з'         => 'z',
		'и'         => 'i',
		'й'         => 'y',
		'к'         => 'k',
		'л'         => 'l',
		'м'         => 'm',
		'н'         => 'n',
		'о'         => 'o',
		'п'         => 'p',
		'р'         => 'r',
		'с'         => 's',
		'т'         => 't',
		'у'         => 'u',
		'ф'         => 'f',
		'х'         => 'h',
		'ц'         => 'ts',
		'ч'         => 'ch',
		'ш'         => 'sh',
		'щ'         => 'sht',
		'ъ'         => 'u',
		'ь'         => 'y',
		'ю'         => 'yu',
		'я'         => 'ya',
		'ѝ'         => 'i',
		'А'         => 'A',
		'Б'         => 'B',
		'В'         => 'V',
		'Г'         => 'G',
		'Д'         => 'D',
		'Е'         => 'E',
		'Ж'         => 'Zh',
		'З'         => 'Z',
		'И'         => 'I',
		'Й'         => 'Y',
		'К'         => 'K',
		'Л'         => 'L',
		'М'         => 'M',
		'Н'         => 'N',
		'О'         => 'O',
		'П'         => 'P',
		'Р'         => 'R',
		'С'         => 'S',
		'Т'         => 'T',
		'У'         => 'U',
		'Ф'         => 'F',
		'Х'         => 'H',
		'Ц'         => 'Ts',
		'Ч'         => 'Ch',
		'Ш'         => 'Sh',
		'Щ'         => 'Sht',
		'Ъ'         => 'U',
		'Ь'         => 'Y',
		'Ю'         => 'Yu',
		'Я'         => 'Ya',
		'Ѝ'         => 'I',
		'№'         => 'No',
		'„'         => '"',
		'“'         => '"',
		'”'         => '"',
		'‘'         => "'",
		'’'         => "'",
		'–'         => '-',
		'—'         => '-',
	];

	/**
	 * Transliterates the text outside URL and placeholder tokens.
	 *
	 * @param string $text Original UTF-8 message.
	 * @return string Transliterated message.
	 */
	public static function to_latin( string $text ): string {
		$protected_tokens = '~(\b(?:https?://|www\.)[^\s<>]+|\{[\p{L}_][\p{L}\p{M}\p{N}_]*\})~iu';
		$parts            = preg_split( $protected_tokens, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return $text;
		}

		$part_count = count( $parts );
		for ( $index = 0; $index < $part_count; $index += 2 ) {
			$parts[ $index ] = strtr( $parts[ $index ], self::LATIN );
		}

		return implode( '', $parts );
	}
}
