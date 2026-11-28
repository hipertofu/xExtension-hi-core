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
			\Minz_Log::notice('hi-core: page non récupérée (' . $e->getMessage() . ')');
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
			$parts = parse_url($url);
			$scheme = strtolower((string)($parts['scheme'] ?? ''));
			$host = (string)($parts['host'] ?? '');
			if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
				throw new \RuntimeException('adresse non HTTP');
			}
			$port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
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
			unset($ch);

			if (in_array($status, [301, 302, 303, 307, 308], true) && is_string($location) && $location !== '') {
				$url = $location;
				continue;
			}
			if ($status < 200 || $status >= 300) {
				throw new \RuntimeException('HTTP ' . $status);
			}
			if ($type !== '' && !str_contains($type, 'html')) {
				throw new \RuntimeException('contenu non HTML');
			}
			return $body;
		}
		throw new \RuntimeException('trop de redirections');
	}

	private static function publicIp(string $host): string {
		$host = trim($host, '[]');
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			$ips = [$host];
		} else {
			$ips = gethostbynamel($host) ?: [];
		}
		if ($ips === []) {
			throw new \RuntimeException('nom de domaine introuvable');
		}
		foreach ($ips as $ip) {
			if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
				throw new \RuntimeException('adresse non publique refusée');
			}
		}
		return $ips[0];
	}
}
