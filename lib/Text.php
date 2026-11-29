<?php
declare(strict_types=1);

namespace HiCore;

/**
 * Turns article HTML into plain text and, when asked, fetches the full web page of an article.
 */
final class Text {
	private const MAX_PAGE_BYTES = 3_000_000;
	private const MAX_REDIRECTS = 3;
	private const FETCH_TIMEOUT = 15;

	public static function htmlToText(string $html): string {
		if ($html === '') {
			return '';
		}
		$html = preg_replace('#<(script|style|noscript|iframe|svg|template|form|button|select)\b[^>]*>.*?</\1\s*>#si', ' ', $html) ?? $html;
		$html = preg_replace('#<li\b[^>]*>#i', "\n- ", $html) ?? $html;
		$html = preg_replace('#<h([1-6])\b[^>]*>#i', "\n\n", $html) ?? $html;
		$html = preg_replace('#<(br|hr)\b[^>]*>#i', "\n", $html) ?? $html;
		$html = preg_replace('#</(p|div|li|h[1-6]|tr|blockquote|section|article|pre|ul|ol|table|figure|figcaption|header|footer)\s*>#i', "\n\n", $html) ?? $html;
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace('/[ \t\x{00A0}\x{202F}]+/u', ' ', $text) ?? $text;
		$text = preg_replace('/ *\n */', "\n", $text) ?? $text;
		$text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
		return trim($text);
	}

	public static function truncate(string $text, int $maxChars): string {
		if ($maxChars <= 0 || mb_strlen($text, 'UTF-8') <= $maxChars) {
			return $text;
		}
		return rtrim(mb_substr($text, 0, $maxChars, 'UTF-8')) . "\n[…]";
	}

	/** Fetch a public web page and return its main text, or '' on any failure. */
	public static function fetchArticle(string $url): string {
		try {
			$html = self::fetchPublicPage($url);
		} catch (\Throwable $e) {
			\Minz_Log::notice('hi-core: page not fetched (' . $e->getMessage() . ')');
			return '';
		}
		return $html === '' ? '' : self::extractMainText($html);
	}

	public static function extractMainText(string $html): string {
		if (!class_exists(\DOMDocument::class)) {
			return self::htmlToText($html);
		}
		$previous = libxml_use_internal_errors(true);
		$doc = new \DOMDocument();
		$loaded = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if (!$loaded) {
			return self::htmlToText($html);
		}
		$xpath = new \DOMXPath($doc);
		foreach (['//script', '//style', '//noscript', '//nav', '//aside', '//footer', '//header', '//form', '//iframe', '//svg'] as $query) {
			$nodes = $xpath->query($query);
			if ($nodes === false) {
				continue;
			}
			foreach (iterator_to_array($nodes) as $node) {
				$node->parentNode?->removeChild($node);
			}
		}

		$best = '';
		foreach (['//article', '//main', '//*[@itemprop="articleBody"]', '//*[contains(@class,"article-body") or contains(@class,"post-content") or contains(@class,"entry-content")]'] as $query) {
			$nodes = $xpath->query($query);
			if ($nodes === false) {
				continue;
			}
			foreach ($nodes as $node) {
				$text = self::htmlToText((string)$doc->saveHTML($node));
				if (mb_strlen($text, 'UTF-8') > mb_strlen($best, 'UTF-8')) {
					$best = $text;
				}
			}
			if (mb_strlen($best, 'UTF-8') > 800) {
				return $best;
			}
		}

		// Fallback: every paragraph of the page.
		$paragraphs = [];
		$nodes = $xpath->query('//p');
		if ($nodes !== false) {
			foreach ($nodes as $node) {
				$text = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
				if (mb_strlen($text, 'UTF-8') >= 40) {
					$paragraphs[] = $text;
				}
			}
		}
		$joined = implode("\n\n", $paragraphs);
		return mb_strlen($joined, 'UTF-8') > mb_strlen($best, 'UTF-8') ? $joined : $best;
	}

	private static function fetchPublicPage(string $url): string {
		if (!function_exists('curl_init')) {
			return '';
		}
		for ($redirect = 0; $redirect <= self::MAX_REDIRECTS; $redirect++) {
			[$url, $host, $port] = self::cleanUrl($url);
			$ip = self::publicIp($host);

			$body = '';
			$ch = curl_init($url);
			if ($ch === false) {
				return '';
			}
			curl_setopt_array($ch, [
				CURLOPT_RETURNTRANSFER => false,
				CURLOPT_HEADER => false,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT => 8,
				CURLOPT_TIMEOUT => self::FETCH_TIMEOUT,
				CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
				CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; FreshRSS-hi/1.0)',
				CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.5'],
				CURLOPT_ENCODING => '',
				CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
					if (strlen($body) + strlen($chunk) > self::MAX_PAGE_BYTES) {
						return 0; // abort: page too large
					}
					$body .= $chunk;
					return strlen($chunk);
				},
			]);
			curl_exec($ch);
			$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			$location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
			$type = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
			$used = (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP);
			unset($ch);

			if ($used !== '' && @inet_pton($used) !== @inet_pton($ip)) {
				// cURL reached another address than the one checked: drop the answer.
				throw new \RuntimeException('non-public address refused');
			}

			if (in_array($status, [301, 302, 303, 307, 308], true) && is_string($location) && $location !== '') {
				$url = $location;
				continue;
			}
			if ($status < 200 || $status >= 300) {
				throw new \RuntimeException('HTTP ' . $status);
			}
			if ($type !== '' && !str_contains($type, 'html')) {
				throw new \RuntimeException('not HTML content');
			}
			return $body;
		}
		throw new \RuntimeException('too many redirects');
	}

	/**
	 * Checks an address and rebuilds it from its checked parts, so that cURL requests exactly what was checked.
	 * @return array{0:string,1:string,2:int} [rebuilt URL, host, port]
	 */
	private static function cleanUrl(string $url): array {
		// Spaces, control characters and backslashes can be read differently by PHP and cURL: refuse them.
		if (preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
			throw new \RuntimeException('bad address');
		}
		$parts = parse_url($url);
		if ($parts === false) {
			throw new \RuntimeException('bad address');
		}
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = strtolower((string)($parts['host'] ?? ''));
		if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
			throw new \RuntimeException('not an HTTP address');
		}
		// No "user:password@" part, and a host made of host characters only.
		if (isset($parts['user']) || isset($parts['pass'])
			|| preg_match('/^(?:[^\/@?#:\[\]]+|\[[0-9a-f:.]+\])$/', $host) !== 1) {
			throw new \RuntimeException('bad address');
		}
		$port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
		if ($port < 1 || $port > 65535) {
			throw new \RuntimeException('bad address');
		}
		$clean = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $port : '')
			. (($parts['path'] ?? '') !== '' ? $parts['path'] : '/')
			. (isset($parts['query']) ? '?' . $parts['query'] : '');
		return [$clean, $host, $port];
	}

	private static function publicIp(string $host): string {
		$host = trim($host, '[]');
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			$ips = [$host];
		} else {
			$ips = gethostbynamel($host) ?: [];
		}
		if ($ips === []) {
			throw new \RuntimeException('unknown domain name');
		}
		// Non-global ranges (RFC 6890) too, when PHP knows them (8.2 and later).
		$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			| (defined('FILTER_FLAG_GLOBAL_RANGE') ? (int)constant('FILTER_FLAG_GLOBAL_RANGE') : 0);
		foreach ($ips as $ip) {
			if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
				throw new \RuntimeException('non-public address refused');
			}
		}
		return $ips[0];
	}
}
