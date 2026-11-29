<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/Client.php';
require_once __DIR__ . '/lib/Pricing.php';
require_once __DIR__ . '/lib/Text.php';

/**
 * hi-core: shared settings and services for the hi-* extensions (1min.ai).
 * Other hi-* extensions call HiCoreExtension::instance() to reach it.
 */
final class HiCoreExtension extends Minz_Extension {
	public const NAME = 'hi-core';
	public const DEFAULT_MODEL = 'gpt-4.1-mini';
	private const MODELS_FILE = 'models.json';
	private const USAGE_FILE = 'usage.json';
	private const MODELS_TTL = 86400;

	/** Display name => language name used in prompts. */
	public const LANGUAGES = [
		'fr' => ['Français', 'French'],
		'en' => ['English', 'English'],
		'es' => ['Español', 'Spanish'],
		'de' => ['Deutsch', 'German'],
		'it' => ['Italiano', 'Italian'],
		'pt' => ['Português', 'Portuguese'],
		'nl' => ['Nederlands', 'Dutch'],
		'pl' => ['Polski', 'Polish'],
		'sv' => ['Svenska', 'Swedish'],
		'ro' => ['Română', 'Romanian'],
		'el' => ['Ελληνικά', 'Greek'],
		'ru' => ['Русский', 'Russian'],
		'uk' => ['Українська', 'Ukrainian'],
		'tr' => ['Türkçe', 'Turkish'],
		'ar' => ['العربية', 'Arabic'],
		'he' => ['עברית', 'Hebrew'],
		'hi' => ['हिन्दी', 'Hindi'],
		'zh' => ['中文', 'Simplified Chinese'],
		'ja' => ['日本語', 'Japanese'],
		'ko' => ['한국어', 'Korean'],
		'vi' => ['Tiếng Việt', 'Vietnamese'],
		'id' => ['Bahasa Indonesia', 'Indonesian'],
	];

	/** @var array<string,array{in:float,out:float,context:int,approx:bool}>|null */
	private ?array $rates = null;

	#[\Override]
	public function init(): void {
		parent::init();
		$this->registerTranslates();
		$this->registerHook(Minz_HookType::JsVars, [$this, 'jsVars']);
		Minz_View::appendStyle($this->getFileUrl('hi-core.css'));
		Minz_View::appendScript($this->getFileUrl('hi-core.js'), cond: false, defer: true, async: false);
	}

	/** The enabled hi-core instance for the current user, or null. */
	public static function instance(): ?self {
		$ext = Minz_ExtensionManager::findExtension(self::NAME);
		return ($ext instanceof self && $ext->isEnabled()) ? $ext : null;
	}

	// ---------------------------------------------------------------- settings

	public function apiKey(): string {
		return trim($this->getUserConfigurationString('api_key') ?? '');
	}

	public function isReady(): bool {
		return $this->apiKey() !== '';
	}

	public function defaultModel(): string {
		$model = $this->getUserConfigurationString('default_model') ?? '';
		return self::isValidModelId($model) ? $model : self::DEFAULT_MODEL;
	}

	public function defaultLanguage(): string {
		$lang = $this->getUserConfigurationString('language') ?? '';
		if (isset(self::LANGUAGES[$lang])) {
			return $lang;
		}
		// Not set yet: the language of the FreshRSS interface, when it is in the list.
		$ui = substr(Minz_Translate::language(), 0, 2);
		return isset(self::LANGUAGES[$ui]) ? $ui : 'en';
	}

	public function timeout(): int {
		return max(10, min(120, $this->getUserConfigurationInt('timeout') ?? 90));
	}

	public function maxTokens(): int {
		return max(256, min(32768, $this->getUserConfigurationInt('max_tokens') ?? 4096));
	}

	public function pricingCsv(): string {
		$csv = $this->getUserConfigurationString('pricing');
		return ($csv === null || trim($csv) === '') ? HiCore\Pricing::defaultCsv() : $csv;
	}

	/** @return array<string,array{in:float,out:float,context:int,approx:bool}> */
	public function pricing(): array {
		return $this->rates ??= HiCore\Pricing::parse($this->pricingCsv());
	}

	public static function isValidModelId(string $model): bool {
		return preg_match('#^[A-Za-z0-9][A-Za-z0-9._/:-]{0,99}$#', $model) === 1;
	}

	public static function languageLabel(string $code): string {
		return self::LANGUAGES[$code][0] ?? $code;
	}

	public static function languagePromptName(string $code): string {
		return self::LANGUAGES[$code][1] ?? 'English';
	}

	// ------------------------------------------------------------------ models

	/** @return list<string> */
	public function modelIds(): array {
		$ids = $this->cachedModelIds()['ids'];
		if ($ids === []) {
			$ids = array_keys($this->pricing());
		}
		$default = $this->defaultModel();
		if (!in_array($default, $ids, true)) {
			$ids[] = $default;
		}
		return $ids;
	}

	/** @return array{fetched_at:int,ids:list<string>} */
	public function cachedModelIds(): array {
		$raw = $this->getFile(self::MODELS_FILE);
		$data = is_string($raw) ? json_decode($raw, true) : null;
		$ids = [];
		if (is_array($data) && is_array($data['ids'] ?? null)) {
			foreach ($data['ids'] as $id) {
				if (is_string($id) && self::isValidModelId($id)) {
					$ids[] = $id;
				}
			}
		}
		return [
			'fetched_at' => is_array($data) && is_int($data['fetched_at'] ?? null) ? $data['fetched_at'] : 0,
			'ids' => $ids,
		];
	}

	/**
	 * Download the list of models available to this API key.
	 * @return list<string>
	 * @throws HiCore\ApiException
	 */
	public function refreshModels(): array {
		$ids = (new HiCore\Client($this->apiKey(), $this->timeout()))->listModels();
		$ids = array_values(array_filter($ids, self::isValidModelId(...)));
		$this->saveFile(self::MODELS_FILE, (string)json_encode(['fetched_at' => time(), 'ids' => $ids], JSON_UNESCAPED_SLASHES));
		return $ids;
	}

	public function modelsAreStale(): bool {
		return time() - $this->cachedModelIds()['fetched_at'] > self::MODELS_TTL;
	}

	/**
	 * Models for drop-down lists, cheapest first, unknown costs last.
	 * @return list<array{id:string,label:string,in:float|null,out:float|null,approx:bool}>
	 */
	public function modelOptions(): array {
		$rates = $this->pricing();
		$options = [];
		foreach ($this->modelIds() as $id) {
			$rate = $rates[$id] ?? null;
			$options[] = [
				'id' => $id,
				'label' => $id . ' — ' . $this->costLabel($id),
				'in' => $rate['in'] ?? null,
				'out' => $rate['out'] ?? null,
				'approx' => $rate['approx'] ?? false,
			];
		}
		usort($options, static function (array $a, array $b): int {
			if ($a['in'] === null || $b['in'] === null) {
				return $a['in'] === $b['in'] ? strnatcasecmp($a['id'], $b['id']) : ($a['in'] === null ? 1 : -1);
			}
			return [$a['in'], $a['out'], $a['id']] <=> [$b['in'], $b['out'], $b['id']];
		});
		return $options;
	}

	public function costLabel(string $model): string {
		$rate = $this->pricing()[$model] ?? null;
		if ($rate === null) {
			return _t('ext.hi_core.cost.unknown');
		}
		return _t('ext.hi_core.cost.label', HiCore\Pricing::formatNumber($rate['in']), HiCore\Pricing::formatNumber($rate['out']), $rate['approx'] ? ' (~)' : '');
	}

	public function estimateCredits(string $model, int $promptTokens, int $completionTokens): ?float {
		return HiCore\Pricing::estimate($this->pricing()[$model] ?? null, $promptTokens, $completionTokens);
	}

	// -------------------------------------------------------------------- chat

	/**
	 * Send a chat request to 1min.ai and record its usage.
	 * @param list<array{role:string,content:string}> $messages
	 * @param array<string,mixed>|null $responseFormat
	 * @return array{content:string,model:string,prompt_tokens:int,completion_tokens:int,credits:float|null}
	 * @throws HiCore\ApiException
	 */
	public function chat(array $messages, string $model = '', int $maxTokens = 0, ?array $responseFormat = null, string $source = 'hi', int $timeout = 0): array {
		if (!$this->isReady()) {
			throw new HiCore\ApiException(_t('ext.hi_core.error.no_key'));
		}
		$model = $model !== '' ? $model : $this->defaultModel();
		if (!self::isValidModelId($model)) {
			throw new HiCore\ApiException(_t('ext.hi_core.error.bad_model_id'));
		}
		$maxTokens = $maxTokens > 0 ? min(32768, $maxTokens) : $this->maxTokens();
		$timeout = $timeout > 0 ? min(120, $timeout) : $this->timeout();
		@set_time_limit($timeout + 30);

		$result = (new HiCore\Client($this->apiKey(), $this->timeout()))->chat($model, $messages, $maxTokens, $responseFormat, $timeout);
		$credits = $this->estimateCredits($model, $result['prompt_tokens'], $result['completion_tokens']);
		$this->recordUsage($source, $model, $result['prompt_tokens'], $result['completion_tokens'], $credits);

		return [
			'content' => $result['content'],
			'model' => $model,
			'prompt_tokens' => $result['prompt_tokens'],
			'completion_tokens' => $result['completion_tokens'],
			'credits' => $credits,
		];
	}

	/**
	 * Runs $run under a lock of this extension's files: shared to read, exclusive to change them,
	 * so that two requests at the same time neither lose an update nor read a file being written.
	 * @template T
	 * @param callable():T $run
	 * @return T
	 */
	private function locked(bool $write, callable $run): mixed {
		$dir = $this->getExtensionUserPath();
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		$handle = @fopen($dir . '/.lock', 'c');
		if ($handle === false) {
			return $run();
		}
		flock($handle, $write ? LOCK_EX : LOCK_SH);
		try {
			return $run();
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	// ------------------------------------------------------------------- usage

	/** @return array{since:string,models:array<string,array{calls:int,prompt:int,completion:int,credits:float}>,sources:array<string,array{calls:int,prompt:int,completion:int,credits:float}>} */
	public function usage(): array {
		return $this->locked(false, fn (): array => $this->usageUnlocked());
	}

	/** @return array{since:string,models:array<string,array{calls:int,prompt:int,completion:int,credits:float}>,sources:array<string,array{calls:int,prompt:int,completion:int,credits:float}>} */
	private function usageUnlocked(): array {
		$raw = $this->getFile(self::USAGE_FILE);
		$data = is_string($raw) ? json_decode($raw, true) : null;
		$clean = static function (mixed $rows): array {
			$out = [];
			if (is_array($rows)) {
				foreach ($rows as $key => $row) {
					if (is_string($key) && is_array($row)) {
						$out[$key] = [
							'calls' => (int)($row['calls'] ?? 0),
							'prompt' => (int)($row['prompt'] ?? 0),
							'completion' => (int)($row['completion'] ?? 0),
							'credits' => (float)($row['credits'] ?? 0),
						];
					}
				}
			}
			return $out;
		};
		return [
			'since' => is_array($data) && is_string($data['since'] ?? null) ? $data['since'] : date('Y-m-d'),
			'models' => $clean(is_array($data) ? ($data['models'] ?? null) : null),
			'sources' => $clean(is_array($data) ? ($data['sources'] ?? null) : null),
		];
	}

	private function recordUsage(string $source, string $model, int $prompt, int $completion, ?float $credits): void {
		try {
			$this->locked(true, function () use ($source, $model, $prompt, $completion, $credits): void {
				$usage = $this->usageUnlocked();
				foreach (['models' => $model, 'sources' => $source] as $group => $key) {
					$row = $usage[$group][$key] ?? ['calls' => 0, 'prompt' => 0, 'completion' => 0, 'credits' => 0.0];
					$row['calls']++;
					$row['prompt'] += $prompt;
					$row['completion'] += $completion;
					$row['credits'] += $credits ?? 0.0;
					$usage[$group][$key] = $row;
				}
				$this->saveFile(self::USAGE_FILE, (string)json_encode($usage, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
			});
		} catch (\Throwable $e) {
			Minz_Log::warning('hi-core: could not save the usage (' . $e->getMessage() . ')');
		}
	}

	// ---------------------------------------------------------------- articles

	public static function findEntry(string $id): ?FreshRSS_Entry {
		if (preg_match('/^\d{1,20}$/', $id) !== 1) {
			return null;
		}
		return FreshRSS_Factory::createEntryDao()->searchById($id);
	}

	/**
	 * Plain text of an article. $mode: 'feed' (flux only), 'auto' (web page if the feed only has an excerpt), 'always' (web page first).
	 * @return array{text:string,source:'feed'|'article'}
	 */
	public function articleText(FreshRSS_Entry $entry, string $mode = 'auto', int $maxChars = 60000): array {
		$feedText = HiCore\Text::htmlToText($entry->content(false));
		$text = $feedText;
		$source = 'feed';
		$link = $entry->link(true);
		$wantsPage = $mode === 'always' || ($mode === 'auto' && mb_strlen($feedText, 'UTF-8') < 1500);
		if ($wantsPage && $link !== '') {
			$page = HiCore\Text::fetchArticle(htmlspecialchars_decode($link, ENT_QUOTES));
			$pageLength = mb_strlen($page, 'UTF-8');
			if (($mode === 'always' && $pageLength > 200) || $pageLength > mb_strlen($feedText, 'UTF-8') + 300) {
				$text = $page;
				$source = 'article';
			}
		}
		return ['text' => HiCore\Text::truncate($text, $maxChars), 'source' => $source];
	}

	/** Title / source / link lines placed before the article text in prompts. */
	public static function articleHeader(FreshRSS_Entry $entry): string {
		$lines = [_t('ext.hi_core.prompt.title', html_entity_decode($entry->title(), ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
		$feed = $entry->feed();
		if ($feed !== null) {
			$lines[] = _t('ext.hi_core.prompt.source', html_entity_decode($feed->name(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		}
		return implode("\n", $lines);
	}

	// -------------------------------------------------------------------- ajax

	/**
	 * Common checks for the AJAX endpoints of hi-* extensions. Returns the hi-core instance or stops with a JSON error.
	 */
	public static function ajaxGuard(Minz_Extension $caller): self {
		if (!FreshRSS_Auth::hasAccess()) {
			self::respondJson(403, ['error' => _t('ext.hi_core.error.session')]);
		}
		if (!Minz_Request::isPost()) {
			self::respondJson(405, ['error' => _t('ext.hi_core.error.request')]);
		}
		if (!FreshRSS_Auth::isCsrfOk()) {
			self::respondJson(403, ['error' => _t('ext.hi_core.error.csrf')]);
		}
		if (!$caller->isEnabled()) {
			self::respondJson(403, ['error' => _t('ext.hi_core.error.ext_disabled', $caller->getName())]);
		}
		$core = self::instance();
		if ($core === null) {
			self::respondJson(409, ['error' => _t('ext.hi_core.error.core_disabled', $caller->getName())]);
		}
		if (!$core->isReady()) {
			self::respondJson(409, ['error' => _t('ext.hi_core.error.need_key')]);
		}
		return $core;
	}

	/** @param array<string,mixed> $payload */
	public static function respondJson(int $status, array $payload): never {
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		http_response_code($status);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
		exit;
	}

	// -------------------------------------------------------------- front-end

	/**
	 * @param array<string,mixed> $vars
	 * @return array<string,mixed>
	 */
	public function jsVars(array $vars): array {
		$languages = [];
		foreach (self::LANGUAGES as $code => $names) {
			$languages[$code] = $names[0];
		}
		$vars['hi_core'] = [
			'ready' => $this->isReady(),
			'defaultModel' => $this->defaultModel(),
			'defaultLanguage' => $this->defaultLanguage(),
			'models' => array_map(static fn (array $o): array => ['id' => $o['id'], 'label' => $o['label']], $this->modelOptions()),
			'languages' => $languages,
			'i18n' => self::jsTexts(),
		];
		return $vars;
	}

	/**
	 * Texts used by hi-core.js, shared with the other hi-* scripts through HiCore.t().
	 * @return array<string,string>
	 */
	private static function jsTexts(): array {
		$keys = ['locale', 'unreachable', 'server_error', 'model_title', 'language_title', 'tokens', 'credits',
			'cost_unknown', 'full_page', 'cached', 'copy', 'copied', 'failed', 'close'];
		$texts = [];
		foreach ($keys as $key) {
			$texts[$key] = _t('ext.hi_core.js.' . $key);
		}
		return $texts;
	}

	// ----------------------------------------------------------- configuration

	#[\Override]
	public function handleConfigureAction(): void {
		parent::handleConfigureAction();
		if (!Minz_Request::isPost()) {
			if ($this->isReady() && $this->modelsAreStale()) {
				$refresh = function (): void {
					try {
						$this->refreshModels();
					} catch (\Throwable $e) {
						// shown on demand with the "test" button
					}
				};
				if ($this->cachedModelIds()['ids'] === []) {
					$refresh();	// No list yet: the page needs one now.
				} else {
					// An old list exists: show it and refresh once the page is sent, so a slow API never delays it.
					register_shutdown_function(static function () use ($refresh): void {
						if (function_exists('fastcgi_finish_request')) {
							fastcgi_finish_request();
						}
						$refresh();
					});
				}
			}
			return;
		}
		if (!FreshRSS_Auth::isCsrfOk()) {
			Minz_Error::error(403);
			return;
		}

		$action = Minz_Request::paramString('hi_action', plaintext: true);
		switch ($action) {
			case 'test':
				$this->testConnection();
				return;
			case 'reset_usage':
				$this->removeFile(self::USAGE_FILE);
				Minz_Request::setGoodNotification(_t('ext.hi_core.notif.usage_reset'));
				return;
			case 'reset_pricing':
				$this->setUserConfigurationValue('pricing', null);
				$this->rates = null;
				Minz_Request::setGoodNotification(_t('ext.hi_core.notif.pricing_reset'));
				return;
		}

		$key = trim(Minz_Request::paramString('api_key', plaintext: true));
		if (Minz_Request::paramBoolean('clear_api_key')) {
			$this->setUserConfigurationValue('api_key', '');
		} elseif ($key !== '') {
			$this->setUserConfigurationValue('api_key', $key);
		}

		$model = trim(Minz_Request::paramString('default_model', plaintext: true));
		if (self::isValidModelId($model)) {
			$this->setUserConfigurationValue('default_model', $model);
		}
		$lang = Minz_Request::paramString('language', plaintext: true);
		if (isset(self::LANGUAGES[$lang])) {
			$this->setUserConfigurationValue('language', $lang);
		}
		$this->setUserConfigurationValue('timeout', max(10, min(120, Minz_Request::paramInt('timeout') ?: 90)));
		$this->setUserConfigurationValue('max_tokens', max(256, min(32768, Minz_Request::paramInt('max_tokens') ?: 4096)));

		$pricing = is_string($_POST['pricing'] ?? null) ? str_replace("\r\n", "\n", $_POST['pricing']) : '';
		if (trim($pricing) !== '' && $pricing !== HiCore\Pricing::defaultCsv()) {
			$this->setUserConfigurationValue('pricing', mb_substr($pricing, 0, 50000, 'UTF-8'));
		} else {
			$this->setUserConfigurationValue('pricing', null);
		}
		$this->rates = null;

		if ($key !== '') {
			$this->testConnection();
		} else {
			Minz_Request::setGoodNotification(_t('ext.hi_core.notif.saved'));
		}
	}

	private function testConnection(): void {
		if (!$this->isReady()) {
			Minz_Request::setBadNotification(_t('ext.hi_core.notif.key_first'));
			return;
		}
		try {
			$ids = $this->refreshModels();
			Minz_Request::setGoodNotification(_t('ext.hi_core.notif.test_ok', count($ids)));
		} catch (\Throwable $e) {
			Minz_Request::setBadNotification(_t('ext.hi_core.notif.test_fail', $e->getMessage()));
		}
	}
}
