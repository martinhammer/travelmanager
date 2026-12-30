<?php

declare(strict_types=1);

namespace OCA\TravelManager\Service;

/**
 * Text cut down to what two emails would agree on. Pure.
 */
final class TextFold {
	/** Letters that have no accent to take off. */
	private const LETTERS = [
		'ø' => 'o', 'æ' => 'ae', 'œ' => 'oe', 'ß' => 'ss', 'ł' => 'l', 'đ' => 'd', 'ð' => 'd', 'þ' => 'th', 'ı' => 'i',
	];

	/** A code without case, spaces and punctuation, or null when nothing is left. */
	public static function code(?string $value): ?string {
		if ($value === null) {
			return null;
		}
		$stripped = preg_replace('/[^A-Z0-9]/', '', strtoupper($value)) ?? '';
		return $stripped === '' ? null : $stripped;
	}

	/**
	 * The words of a text, without case, accents and punctuation. An apostrophe
	 * joins, because senders drop it: O'Brien is OBRIEN on a ticket.
	 *
	 * @return list<string>
	 */
	public static function words(string $value): array {
		$value = mb_strtolower(mb_scrub($value, 'UTF-8'), 'UTF-8');
		// The server ships a polyfill for this one when PHP lacks intl.
		$decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);
		if (is_string($decomposed)) {
			$value = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $value;
		}
		$value = preg_replace('/[\'’`´]/u', '', strtr($value, self::LETTERS)) ?? $value;
		$words = preg_split('/[^\p{L}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY);
		return $words === false ? [] : $words;
	}
}
