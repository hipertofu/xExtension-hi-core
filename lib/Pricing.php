<?php
declare(strict_types=1);

namespace HiCore;

/**
 * 1min.ai credit rates, expressed in credits per 500 words (input / output),
 * keyed by the model id used by the OpenAI-compatible API.
 */
final class Pricing {
	/** Average number of words per token, used to turn token usage into credits. */
	public const WORDS_PER_TOKEN = 0.75;

	/** Default rates; defaultCsv() puts a translated comment header above them. */
	public const DEFAULT_CSV = <<<'CSV'
gpt-4o-mini;300;1201;170667
gpt-4o;5003;20010;170667
gpt-4.1-mini;800;3202;1396768
gpt-4.1;4002;16008;1396768
gpt-5-nano;100;800;533333
gpt-5-mini;500;4002;533333
gpt-5;2501;20010;533333
gpt-5.1;2501;20010;533333
gpt-5.2;3502;28014;533333
gpt-5.4-nano;400;2501;533333
gpt-5.4-mini;1501;9005;533333
gpt-5.4;5003;30015;1400000
gpt-5.5;10005;60030;1400000
gpt-5.6-luna;2001;12006;1400000
gpt-5.6-terra;5003;30015;1400000
gpt-5.6-sol;10005;60030;1400000
gpt-6-luna;200;1001;1400000
gpt-6-sol;4002;20010;1400000
gpt-6-astra;20010;100050;1400000
gpt-6.1-terra;2001;10005;1400000
gpt-6.1-sol;4002;20010;1400000
gpt-6.2-sol;4002;20010;1400000
gpt-6.2-astra;16008;80040;1400000
o3;4002;16008;266667
deepseek-flash;600;2401;1333333
deepseek-v4-pro;2641;7924;1333333
qwen-flash;500;4002;1333333
qwen-plus;800;2401;170667
qwen-max;3202;12806;43691
qwen3.6-flash;500;3002;1333333
qwen3.6-plus;1001;6003;1333333
qwen3.7-flash;60;260;1333333
qwen3.7-plus;800;3202;1333333
qwen3.7-max;5003;15008;1333333
qwen3.8-flash;300;940;1333333
qwen3.8-max;4002;12006;1333333
qwen4-max;3002;9005;1333333
glm-5;2001;6403;266667
glm-5.1;2801;8804;266667
glm-5.2;2801;8804;1333333
glm-5.3;2801;8804;1333333
glm-5.3-flash;300;1001;1333333
open-mistral-nemo;300;300;170667
ministral-14b-latest;400;400;341333
mistral-small-2603;300;1201;341333
mistral-small-latest;300;1201;341333 ~
mistral-medium-3-5;3002;15008;341333
mistral-medium-latest;3002;15008;341333 ~
mistral-large-2512;1001;3002;341333 ~
mistral-large-4;1401;4202;1333333
mistral-large-latest;1401;4202;1333333 ~
magistral-small-latest;1001;3002;170667
magistral-medium-latest;4002;10005;170667
moonshotai/kimi-k2.6;1901;8004;349525
moonshotai/kimi-k2.7-code;1901;8004;349525
moonshotai/kimi-k3.1-pro;4002;20010;1398101
meta/muse-ember;200;1001;1398101
meta/muse-spark-1.1;2501;8504;1398101
meta/muse-spark-1.2;2501;8504;1398101
meta/muse-spark-1.3;2501;8504;1398101
meta/muse-wonder;8004;40020;1398101
CSV;

	/**
	 * @return array<string,array{in:float,out:float,context:int,approx:bool}>
	 */
	public static function parse(string $csv): array {
		$rates = [];
		foreach (preg_split('/\R/', $csv) ?: [] as $line) {
			$line = trim($line);
			if ($line === '' || str_starts_with($line, '#')) {
				continue;
			}
			$approx = str_contains($line, '~');
			$parts = array_map('trim', explode(';', str_replace('~', '', $line)));
			if (count($parts) < 3 || $parts[0] === '' || !is_numeric($parts[1]) || !is_numeric($parts[2])) {
				continue;
			}
			$rates[$parts[0]] = [
				'in' => (float)$parts[1],
				'out' => (float)$parts[2],
				'context' => isset($parts[3]) && is_numeric($parts[3]) ? (int)$parts[3] : 0,
				'approx' => $approx,
			];
		}
		return $rates;
	}

	/** @param array{in:float,out:float,context:int,approx:bool}|null $rate */
	public static function estimate(?array $rate, int $promptTokens, int $completionTokens): ?float {
		if ($rate === null) {
			return null;
		}
		$inWords = $promptTokens * self::WORDS_PER_TOKEN;
		$outWords = $completionTokens * self::WORDS_PER_TOKEN;
		return round(($inWords / 500) * $rate['in'] + ($outWords / 500) * $rate['out'], 1);
	}

	/** Default cost table as shown in the configuration page, with its help lines in the user's language. */
	public static function defaultCsv(): string {
		return \_t('ext.hi_core.csv_header') . "\n" . self::DEFAULT_CSV;
	}

	public static function formatNumber(float $value): string {
		$decimals = $value < 10 && floor($value) !== $value ? 1 : 0;
		return number_format($value, $decimals, \_t('ext.hi_core.number.decimal'), \_t('ext.hi_core.number.thousands'));
	}
}
