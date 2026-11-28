# hi-core

FreshRSS extension. [English](#english) · [Français](#français)

## English

Shared base for the hi-* extensions. It talks to the [1min.ai](https://1min.ai) API (OpenAI-compatible) and is used by hi-summary, hi-translate and hi-tags.

### Features

- 1min.ai API key, stored in your FreshRSS user settings
- Model list fetched from the API, with the cost of each model
- Default model, default language, timeout and token limit
- Usage tracking: calls, tokens and estimated credits per extension
- Connection test from the configuration page
- Interface in English, French, German, Spanish and Ukrainian (follows the FreshRSS language)

### Installation

1. Go to the `extensions/` folder of your FreshRSS instance.
2. Run `git clone https://github.com/hipertofu/xExtension-hi-core.git`, or download the archive and unzip it there as a `xExtension-hi-core` folder.
3. Enable **hi-core**, open its configuration and enter your 1min.ai API key.

Settings are in **Configuration → Extensions → hi-core**. Tested with FreshRSS 1.30.4 (PHP 8.1+).

## Français

Base commune des extensions hi-*. Elle dialogue avec l’API [1min.ai](https://1min.ai) (compatible OpenAI) et sert à hi-summary, hi-translate et hi-tags.

### Fonctionnalités

- Clé API 1min.ai, enregistrée dans tes réglages utilisateur FreshRSS
- Liste des modèles récupérée depuis l’API, avec le coût de chacun
- Modèle par défaut, langue par défaut, délai d’attente et limite de jetons
- Suivi de la consommation : appels, jetons et crédits estimés par extension
- Test de connexion depuis la page de configuration
- Interface en anglais, français, allemand, espagnol et ukrainien (suit la langue de FreshRSS)

### Installation

1. Va dans le dossier `extensions/` de ton instance FreshRSS.
2. Lance `git clone https://github.com/hipertofu/xExtension-hi-core.git`, ou télécharge l’archive et décompresse-la dans un dossier `xExtension-hi-core`.
3. Active **hi-core**, ouvre sa configuration et saisis ta clé API 1min.ai.

Les réglages sont dans **Configuration → Extensions → hi-core**. Testé avec FreshRSS 1.30.4 (PHP 8.1+).

## License / Licence

[AGPL-3.0](LICENSE), like FreshRSS.
