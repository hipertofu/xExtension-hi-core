<?php
declare(strict_types=1);

namespace HiCore;

final class ApiException extends \RuntimeException {
}

/**
 * Minimal client for the 1min.ai OpenAI-compatible API.
 * No automatic retry: each retried POST is a new, billed generation.
 */
final class Client {
	public const BASE_URL = 'https://api.1min.ai/openai/v1';

	public function __construct(
		private readonly string $apiKey,
		private readonly int $timeout = 90,
	) {
	}

	/** @return list<string> */
	public function listModels(): array {
		$data = $this->request('GET', '/models', null, 20);
		$ids = [];
		$items = $data['data'] ?? [];
		if (is_array($items)) {
			foreach ($items as $item) {
				if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
					$ids[] = $item['id'];
				}
			}
		}
		$ids = array_values(array_unique($ids));
		sort($ids, SORT_NATURAL | SORT_FLAG_CASE);
		return $ids;
	}

	/**
	 * @param list<array{role:string,content:string}> $messages
	 * @param array<string,mixed>|null $responseFormat
	 * @return array{content:string,model:string,prompt_tokens:int,completion_tokens:int,finish_reason:string}
	 */
	public function chat(string $model, array $messages, int $maxTokens, ?array $responseFormat = null, int $timeout = 0): array {
		$payload = [
			'model' => $model,
			'messages' => $messages,
			'max_completion_tokens' => $maxTokens,
		];
		if ($responseFormat !== null) {
			$payload['response_format'] = $responseFormat;
		}
		$data = $this->request('POST', '/chat/completions', $payload, $timeout > 0 ? $timeout : $this->timeout);

		$choice = is_array($data['choices'] ?? null) ? ($data['choices'][0] ?? null) : null;
		if (!is_array($choice)) {
			throw new ApiException('Réponse inattendue de 1min.ai (aucune réponse du modèle).');
		}
		$message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
		$refusal = $message['refusal'] ?? null;
		if (is_string($refusal) && trim($refusal) !== '') {
			throw new ApiException('Le modèle a refusé de répondre : ' . trim($refusal));
		}
		$content = is_string($message['content'] ?? null) ? trim($message['content']) : '';
		$finish = is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : '';
		if ($content === '') {
			throw new ApiException($finish === 'length'
				? 'Réponse vide : la limite de tokens a été atteinte avant la fin. Augmente « Tokens max » ou choisis un autre modèle.'
				: 'Le modèle a renvoyé une réponse vide.');
		}
		$usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];

		return [
			'content' => $content,
			'model' => is_string($data['model'] ?? null) && $data['model'] !== '' ? $data['model'] : $model,
			'prompt_tokens' => is_numeric($usage['prompt_tokens'] ?? null) ? (int)$usage['prompt_tokens'] : 0,
			'completion_tokens' => is_numeric($usage['completion_tokens'] ?? null) ? (int)$usage['completion_tokens'] : 0,
			'finish_reason' => $finish,
		];
	}

	/**
	 * @param array<string,mixed>|null $payload
	 * @return array<string,mixed>
	 */
	private function request(string $method, string $path, ?array $payload, int $timeout): array {
		if (!function_exists('curl_init')) {
			throw new ApiException('L\'extension PHP « curl » est absente du serveur.');
		}
		if ($this->apiKey === '') {
			throw new ApiException('Clé API 1min.ai manquante : renseigne-la dans la configuration de hi-core.');
		}

		$headers = [
			'Authorization: Bearer ' . $this->apiKey,
			'Accept: application/json',
		];
		$ch = curl_init(self::BASE_URL . $path);
		if ($ch === false) {
			throw new ApiException('Impossible d\'initialiser la connexion vers 1min.ai.');
		}
		$options = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => max(5, $timeout),
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_USERAGENT => 'FreshRSS-hi/1.0',
		];
		if ($method === 'POST') {
			try {
				$body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
			} catch (\JsonException $e) {
				throw new ApiException('Impossible d\'encoder la requête : ' . $e->getMessage());
			}
			$options[CURLOPT_POST] = true;
			$options[CURLOPT_POSTFIELDS] = $body;
			$headers[] = 'Content-Type: application/json';
		}
		$options[CURLOPT_HTTPHEADER] = $headers;
		curl_setopt_array($ch, $options);

		$raw = curl_exec($ch);
		$errno = curl_errno($ch);
		$error = curl_error($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		unset($ch);

		if (!is_string($raw) || $errno !== 0) {
			if ($errno === CURLE_OPERATION_TIMEDOUT) {
				throw new ApiException("Pas de réponse de 1min.ai après {$timeout} s. Essaie un modèle plus rapide (mini, flash, nano).");
			}
			throw new ApiException('Connexion à 1min.ai impossible : ' . ($error !== '' ? $error : 'erreur inconnue'));
		}

		$data = json_decode($raw, true);
		if ($status < 200 || $status >= 300) {
			$message = 'HTTP ' . $status;
			if (is_array($data) && is_array($data['error'] ?? null) && is_string($data['error']['message'] ?? null)) {
				$message = $data['error']['message'];
			} elseif (is_array($data) && is_string($data['message'] ?? null)) {
				$message = $data['message'];
			}
			$hint = match (true) {
				$status === 401, $status === 403 => ' — vérifie la clé API dans hi-core.',
				$status === 429 => ' — crédits insuffisants ou trop de requêtes (60/min).',
				$status === 400 => ' — ce modèle n\'accepte peut-être pas cette requête, essaie-en un autre.',
				default => '',
			};
			throw new ApiException("1min.ai a répondu {$status} : {$message}{$hint}");
		}
		if (!is_array($data)) {
			throw new ApiException('Réponse illisible de 1min.ai.');
		}
		return $data;
	}
}
