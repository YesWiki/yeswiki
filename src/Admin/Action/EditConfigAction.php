<?php

namespace YesWiki\Admin\Action;

use YesWiki\Core\YesWikiAction;
use YesWiki\Files\Service\LocalFiles;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\BotGuard;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\ConfigurationFileProvider;
use YesWiki\Kernel\Service\ConfigurationService;
use YesWiki\Kernel\Service\EnvironmentConfiguration;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\LanguageService;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\UrlFormatter;

class EditConfigAction extends YesWikiAction implements RegisteredAction, ProvidesComponents
{
    /** `{{editconfig}}` in page content -- stated, not inferred from the filename. */
    public static function performableName(): string
    {
        return 'editconfig';
    }

    public function components(): array
    {
        return [
            Component::for('editconfig')
                ->category(Category::Admin)
                ->label(_t('AB_management_editconfig_label'))
                ->icon('settings')
                ->previewHeight('200px')
                ->adminOnly(),
        ];
    }

    private const SAVE_NAME = 'save_config';
    private const SAVED_NAME = 'saved_config';
    private const CONFIG_POSTFIX = '_editable_config_params';

    private const ARCHIVE_KEYS = ['max_nb_files', 'preupdate_backup_activated', 'schedule', 'schedule_type', 'scheduled_keep'];

    private const REFUSED_NAME = 'refused';

    private const META_KEYS = ['robots'];

    private const QRCODE_KEYS = [
        'relation_form_id', 'default_relation_type', 'default_entity_type',
        'default_entity_form', 'default_user_form', 'visualisation_refresh_period',
    ];

    private const ATTACH_VIDEO_KEYS = ['default_video_service', 'default_peertube_instance'];
    private const ATTACH_CONFIG_KEYS = ['max_file_size'];

    private const CONTACT_KEYS = [
        'contact_use_long_wiki_urls_in_emails', 'contact_mail_func', 'contact_smtp_host',
        'contact_smtp_port', 'contact_smtp_user', 'contact_smtp_pass', 'contact_smtp_secure',
        'contact_smtp_verify_peer', 'contact_dkim_domain', 'contact_dkim_selector', 'contact_dkim_private_key',
        'contact_debug', 'contact_disable_email_for_password',
    ];

    private const BAZAR_KEYS = [
        'baz_map_center_lat', 'baz_map_center_lon', 'baz_map_zoom', 'baz_map_height',
        'BAZ_ADRESSE_MAIL_ADMIN', 'BAZ_ENVOI_MAIL_ADMIN', 'bazarIgnoreAcls',
    ];
    private const AUTHORIZED_KEYS = [
        'yeswiki_name' => 'core',
        'root_page' => 'core',
        'default_language' => 'core',
        'other_languages' => 'core',
        'favicon' => 'core',
        'debug' => 'core',
        'timezone' => 'core',
        'revisionscount' => 'core',
        'default_comment_avatar' => 'core',
        'favorites_activated' => 'core',
        'preview_before_save' => 'core',

        'default_read_acl' => 'access',
        'default_write_acl' => 'access',
        'default_comment_acl' => 'access',
        'default_suggest_acl' => 'access',
        'comments_activated' => 'access',
        'comments_handler' => 'access',
        'allow_doubleclic' => 'access',

        'herse_id' => 'herse',
        'herse_password' => 'herse',

        'sync_secret' => 'import',

        'password_for_editing' => 'security',
        'password_for_editing_message' => 'security',
        'htmlPurifierActivated' => 'security',
        'htmlPurifierSafeIframeRegexp' => 'security',
        'allowed_methods_in_iframe' => 'security',
        'signup_email_activation' => 'security',
        'user_activation_key_length' => 'security',
        'use_alerte' => 'security',
        'altcha' => 'security',
        'wiki_status' => 'security',

        'contact_from' => 'contact',
        'mail_custom_message' => 'contact',

        'hide_keywords' => 'tags',

        'meta_keywords' => 'templates',
        'meta_description' => 'templates',
    ];

    /** @var list<mixed>|null the authorized keys, built once per request */
    private $keys;
    /** @var array<string, string>|null key name => the extension it belongs to */
    private $associatedExtensions;

    /** @var ConfigurationService */
    protected $configurationService;

    /** @var array<string, string> the fields the environment sets, as field => the variable's name */
    private array $setByTheEnvironment = [];

    public function formatArguments($arg)
    {
        return [
            'saving' => $this->formatBoolean($this->getRequest()->request->all(), false, self::SAVE_NAME),
            'saved' => $this->formatBoolean($this->getRequest()->query->all(), false, self::SAVED_NAME),
            'refused' => (string)$this->getRequest()->query->get(self::REFUSED_NAME, ''),
            'post' => $this->getRequest()->request->all(),
        ];
    }

    /**
     * @return string
     */
    public function run()
    {
        $this->keys = null;
        $this->associatedExtensions = null;
        if (!$this->getService(AclService::class)->isAdmin()) {
            return $this->render('@core/alert-message.twig', [
                'type' => 'danger',
                'message' => get_class($this) . ' : ' . _t('BAZ_NEED_ADMIN_RIGHTS'),
            ]);
        }
        if (!$this->getService(ConfigurationService::class)->canSaveSettings()) {
            return $this->render('@core/alert-message.twig', [
                'type' => 'danger',
                'message' => _t('ERROR_NO_ACCESS') . ' ' . _t('FILE_WRITE_PROTECTED'),
            ]);
        }

        $this->configurationService = $this->getService(ConfigurationService::class);

        $output = '';
        if ($this->arguments['saving']) {
            $refused = $this->refuseAnInvalidSchedule();
            $this->save();
            $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', [self::SAVED_NAME => '1'] + ($refused === '' ? [] : [self::REFUSED_NAME => $refused]), false));
        } elseif ($this->arguments['saved']) {
            $output .= $this->render('@core/alert-message.twig', [
                'type' => 'info',
                'message' => _t('EDIT_CONFIG_SAVE'),
            ]);
            if ($this->arguments['refused'] !== '') {
                $output .= $this->render('@core/alert-message.twig', [
                    'type' => 'warning',
                    'message' => _t('EDIT_CONFIG_SCHEDULE_REFUSED', ['value' => htmlspecialchars($this->arguments['refused'])]),
                ]);
            }
        }

        $legacy = ConfigurationFileProvider::getConfigFileFromEnv();
        if ((new LocalFiles())->isFile($legacy)) {
            $output .= $this->render('@core/alert-message.twig', [
                'type' => 'warning',
                'message' => _t('EDIT_CONFIG_FILE_STILL_READ', ['file' => basename($legacy)]),
            ]);
        }

        list($data, $placeholders, $associatedExtensions) = $this->getDataFromConfigFile();
        $keysList = [];
        foreach ($data as $key => $value) {
            if (!empty($associatedExtensions[$key])) {
                $keysList[$associatedExtensions[$key]] = array_merge($keysList[$associatedExtensions[$key]] ?? [], [$key => $value]);
            } else {
                $keysList[''] = array_merge($keysList[''] ?? [], [$key => $value]);
            }
        }

        $defaultLanguage = $this->params->has('default_language') ? $this->params->get('default_language') : null;

        return $output . $this->render('@core/edit-config.twig', [
            'SAVE_NAME' => self::SAVE_NAME,
            'keysList' => $keysList,
            'placeholders' => $placeholders,
            'setByTheEnvironment' => $this->setByTheEnvironment,
            'help' => $this->getHelp(),
            'languages' => $this->languageChoices(),

            'defaultLanguage' => is_scalar($defaultLanguage) ? (string)$defaultLanguage : '',
            'otherLanguages' => $this->params->has('other_languages') ? (array)$this->params->get('other_languages') : [],
            'botGuardRefusals' => $this->getService(BotGuard::class)->refusedLastDays(7),
        ]);
    }

    /**
     * The languages this wiki could offer: what YesWiki is translated into, here.
     *
     * @return array<string, string> code => the language's own name for itself
     */
    private function languageChoices(): array
    {
        $language = $this->getService(LanguageService::class);
        $names = $language->languagesList();
        $choices = [];
        foreach ($language->installedLanguages() as $code) {
            $choices[(string)$code] = (string)($names[$code]['nativeName'] ?? $code);
        }

        return $choices;
    }

    /**
     * get AUTHORIZED_KEYS return array [$keys,$associatedExtensions].
     *
     * @return array{list<mixed>, array<string, string>}
     */
    private function getAuthorizedKeys(): array
    {
        if (is_null($this->keys) || is_null($this->associatedExtensions)) {
            $associatedExtensions = self::AUTHORIZED_KEYS;
            $keys = array_keys(self::AUTHORIZED_KEYS);

            $keys[] = ['archive' => self::ARCHIVE_KEYS];
            foreach (self::ARCHIVE_KEYS as $archiveKey) {
                $associatedExtensions["archive[{$archiveKey}]"] = 'security';
            }

            $keys[] = ['meta' => self::META_KEYS];
            foreach (self::META_KEYS as $metaKey) {
                $associatedExtensions["meta[{$metaKey}]"] = 'templates';
            }

            $keys[] = ['qrcode_config' => self::QRCODE_KEYS];
            foreach (self::QRCODE_KEYS as $qrcodeKey) {
                $associatedExtensions["qrcode_config[{$qrcodeKey}]"] = 'qrcode';
            }

            $keys[] = ['attach-video-config' => self::ATTACH_VIDEO_KEYS];
            foreach (self::ATTACH_VIDEO_KEYS as $attachVideoKey) {
                $associatedExtensions["attach-video-config[{$attachVideoKey}]"] = 'attach';
            }
            $keys[] = ['attach_config' => self::ATTACH_CONFIG_KEYS];
            foreach (self::ATTACH_CONFIG_KEYS as $attachConfigKey) {
                $associatedExtensions["attach_config[{$attachConfigKey}]"] = 'attach';
            }

            foreach (self::CONTACT_KEYS as $contactKey) {
                $keys[] = $contactKey;
                $associatedExtensions[$contactKey] = 'contact';
            }

            foreach (self::BAZAR_KEYS as $bazarKey) {
                $keys[] = $bazarKey;
                $associatedExtensions[$bazarKey] = 'bazar';
            }

            foreach ($this->getService(\YesWiki\Kernel\Service\ExtensionRegistry::class)->all() as $extensionFolder) {
                $matches = [];
                if (preg_match('/(?:\/?tools\/?)?([^\/]+)\/?/', $extensionFolder, $matches)) {
                    $extensionName = $matches[1];
                    $paramName = $extensionName . self::CONFIG_POSTFIX;
                    if ($this->params->has($paramName)) {
                        $keysToMerge = $this->params->get($paramName);
                        if (!empty($keysToMerge)) {
                            if (is_array($keysToMerge)) {
                                $keys = array_merge($keys, $keysToMerge);
                                $keyNames = $this->prepareKeyNames($keysToMerge, true);
                                foreach ($keyNames as $keyName) {
                                    $associatedExtensions[$keyName] = $extensionName;
                                }
                            } elseif (is_string($keysToMerge)) {
                                $keys[] = $keysToMerge;
                                $associatedExtensions[$keysToMerge] = $extensionName;
                            }
                        }
                    }
                }
            }

            $scannedKeysNames = $this->lockedParams();
            $scannedKeys = [];
            foreach ($keys as $key) {
                if (is_array($key)) {
                    foreach ($key as $firstLevel => $secondLevelKeys) {
                        if (!in_array($firstLevel, $scannedKeysNames)) {
                            $scannedKeysNames[] = $firstLevel;
                            $scannedKeys[] = $key;
                            break;
                        }
                    }
                } else {
                    if (!in_array($key, $scannedKeysNames)) {
                        $scannedKeysNames[] = $key;
                        $scannedKeys[] = $key;
                    }
                }
            }
            $this->keys = $scannedKeys;
            $this->associatedExtensions = $associatedExtensions;
        }

        return [$this->keys, $this->associatedExtensions];
    }

    /**
     * The params named in edit_config_locked_params, which the form neither shows nor saves.
     *
     * @return list<string>
     */
    private function lockedParams(): array
    {
        if (!$this->params->has('edit_config_locked_params')) {
            return [];
        }
        $locked = $this->params->get('edit_config_locked_params');
        if (is_string($locked)) {
            $locked = explode(',', $locked);
        }

        return is_array($locked) ? array_values(array_filter(array_map(fn ($name) => is_scalar($name) ? trim((string)$name) : '', $locked))) : [];
    }

    /**
     * prepare array of $keyNames from $keys recursive.
     *
     * @param array<array-key, mixed>|string $keys
     *
     * @return list<string> [$keyName1,$keyName2]
     */
    private function prepareKeyNames($keys, bool $firstLevel = false): array
    {
        if (is_string($keys)) {
            return $firstLevel ? [$keys] : ["[{$keys}]"];
        }

        $result = [];
        $isList = $this->arrayIsList($keys);
        foreach ($keys as $key => $value) {
            $subLevelKeyNames = $this->prepareKeyNames($value, $firstLevel && $isList);
            foreach ($subLevelKeyNames as $subLevelKeyName) {
                $result[] = ($isList ? '' : ($firstLevel ? $key : "[{$key}]")) . $subLevelKeyName;
            }
        }

        return $result;
    }

    /**
     * could be replace by array_is_list since php 8.1.
     *
     * @param array<array-key, mixed> $array
     */
    private function arrayIsList(array $array): bool
    {
        $keys = array_keys($array);
        foreach ($keys as $index => $key) {
            if (strval($index) != strval($key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * save data to yeswiki.config.php.
     *
     * @return bool true if successfull
     */
    /** Puts the stored `archive[schedule]` back in the post when the posted one is no cron expression; answers the refused value. */
    private function refuseAnInvalidSchedule(): string
    {
        $posted = $this->arguments['post']['archive']['schedule'] ?? null;
        if (!is_string($posted) || \YesWiki\Admin\Service\ArchiveSchedule::acceptsCron($posted)) {
            return '';
        }
        $archive = $this->params->has('archive') ? $this->params->get('archive') : [];
        $this->arguments['post']['archive']['schedule'] = is_array($archive) && is_string($archive['schedule'] ?? null) ? $archive['schedule'] : '';

        return $posted;
    }

    private function save(): bool
    {
        $config = $this->configurationService->getConfiguration(ConfigurationFileProvider::getConfigFileFromEnv());
        $config->load();

        $keysAsArray = $this->convertKeysAsArray($this->getAuthorizedKeys()[0]);
        $forced = $this->forcedByTheEnvironment($keysAsArray);
        foreach ($keysAsArray as $keyAsArray) {
            if (!empty($keyAsArray) && !isset($forced[(string)$keyAsArray[0]])) {
                $length = count($keyAsArray);
                $firstLevelKey = $keyAsArray[0];
                switch ($length) {
                    case 1:
                        $new_value = $this->arguments['post'][$firstLevelKey] ?? null;
                        if (is_array($new_value)) {
                            $config->$firstLevelKey = array_values(array_filter($new_value, 'is_string'));
                        } elseif (is_null($new_value) || $new_value === '') {
                            unset($config->$firstLevelKey);
                        } else {
                            $config->$firstLevelKey = $this->strtoarray($new_value);
                        }
                        break;
                    case 2:
                        $new_value =
                            isset($this->arguments['post'][$firstLevelKey])
                            && isset($this->arguments['post'][$firstLevelKey][$keyAsArray[1]])
                            ? $this->arguments['post'][$firstLevelKey][$keyAsArray[1]]
                            : null;
                        if (is_null($new_value) || $new_value === '') {
                            if (isset($config->$firstLevelKey) && isset($config->$firstLevelKey[$keyAsArray[1]])) {
                                $tmp = $config->$firstLevelKey;
                                unset($tmp[$keyAsArray[1]]);
                                if (empty($tmp)) {
                                    unset($config->$firstLevelKey);
                                } else {
                                    $config->$firstLevelKey = $tmp;
                                }
                            }
                        } else {
                            if (isset($config->$firstLevelKey) && is_array($config->$firstLevelKey)) {
                                $config->$firstLevelKey = array_merge($config->$firstLevelKey, [$keyAsArray[1] => $this->strtoarray($new_value)]);
                            } else {
                                $config->$firstLevelKey = [$keyAsArray[1] => $this->strtoarray($new_value)];
                            }
                        }
                        break;
                    case 3:
                        $new_value =
                            isset($this->arguments['post'][$firstLevelKey])
                            && isset($this->arguments['post'][$firstLevelKey][$keyAsArray[1]])
                            && isset($this->arguments['post'][$firstLevelKey][$keyAsArray[1]][$keyAsArray[2]])
                            ? $this->arguments['post'][$firstLevelKey][$keyAsArray[1]][$keyAsArray[2]]
                            : null;
                        if (is_null($new_value) || $new_value === '') {
                            if (
                                isset($config->$firstLevelKey)
                                && isset($config->$firstLevelKey[$keyAsArray[1]])
                                && isset($config->$firstLevelKey[$keyAsArray[1]][$keyAsArray[2]])
                            ) {
                                $tmp = $config->$firstLevelKey;
                                unset($tmp[$keyAsArray[1]][$keyAsArray[2]]);
                                if (empty($tmp[$keyAsArray[1]])) {
                                    unset($tmp[$keyAsArray[1]]);
                                }
                                if (empty($tmp)) {
                                    unset($config->$firstLevelKey);
                                } else {
                                    $config->$firstLevelKey = $tmp;
                                }
                            }
                        } else {
                            if (isset($config->$firstLevelKey) && is_array($config->$firstLevelKey)) {
                                if (isset($config->$firstLevelKey[$keyAsArray[1]]) && is_array($config->$firstLevelKey[$keyAsArray[1]])) {
                                    $tmp = $config->$firstLevelKey;
                                    $tmp[$keyAsArray[1]] = array_merge($tmp[$keyAsArray[1]], [$keyAsArray[2] => $this->strtoarray($new_value)]);
                                    $config->$firstLevelKey = $tmp;
                                } else {
                                    $config->$firstLevelKey = array_merge(
                                        $config->$firstLevelKey,
                                        [
                                            $keyAsArray[1] => [
                                                $keyAsArray[2] => $this->strtoarray($new_value),
                                            ],
                                        ]
                                    );
                                }
                            } else {
                                $config->$firstLevelKey = [
                                    $keyAsArray[1] => [
                                        $keyAsArray[2] => $this->strtoarray($new_value),
                                    ],
                                ];
                            }
                        }
                        break;

                    default:
                        break;
                }
            }
        }

        $written = $config->write();
        if ($written) {
            $this->getService(Journal::class)->audit('config.write', basename(ConfigurationFileProvider::getConfigFileFromEnv()));
        }

        return $written;
    }

    /**
     * The first-level keys among those the environment or private/.env set, as key => the variable's name.
     *
     * @param list<list<array-key>> $keysAsArray
     *
     * @return array<string, string>
     */
    private function forcedByTheEnvironment(array $keysAsArray): array
    {
        $keys = array_values(array_unique(array_map(static fn (array $keyAsArray): string => (string)($keyAsArray[0] ?? ''), $keysAsArray)));

        return array_intersect_key(EnvironmentConfiguration::forcedNames($keys), array_flip($keys));
    }

    /**
     * get data from config file.
     *
     * @return array{array<string, string>, array<string, string>, array<string, string>} [$data,$placeholders,$associatedExtensions] format ['name' => string $value,'name2'=> "['ee'=>'yy',...]"]
     */
    private function getDataFromConfigFile(): array
    {
        $config = $this->configurationService->getConfiguration(ConfigurationFileProvider::getConfigFileFromEnv());
        $config->load();
        $data = [];
        $placeholders = [];
        list($keys, $associatedExtensions) = $this->getAuthorizedKeys();
        $keysAsArray = $this->convertKeysAsArray($keys);
        $forced = $this->forcedByTheEnvironment($keysAsArray);
        $this->setByTheEnvironment = [];
        foreach ($keysAsArray as $keyAsArray) {
            if (!empty($keyAsArray)) {
                $length = count($keyAsArray);
                $firstLevelKey = $keyAsArray[0];
                $keyName = $firstLevelKey . ($length > 1 ? '[' . implode('][', array_slice($keyAsArray, 1)) . ']' : '');
                if (isset($forced[(string)$firstLevelKey])) {
                    $data[$keyName] = '';
                    $this->setByTheEnvironment[$keyName] = $forced[(string)$firstLevelKey];
                    continue;
                }
                $hasDefault = $this->params->has($firstLevelKey);
                $default = $hasDefault ? $this->params->get($firstLevelKey) : null;
                switch ($length) {
                    case 1:
                        if (isset($config->$firstLevelKey)) {
                            $data[$keyName] = $this->array2Str($config->$firstLevelKey);
                        } else {
                            $data[$keyName] = '';
                        }
                        if ($hasDefault) {
                            $placeholders[$keyName] = $this->array2Str($default);
                        }
                        break;
                    case 2:
                        if (
                            isset($config->$firstLevelKey)
                            && isset($config->$firstLevelKey[$keyAsArray[1]])
                        ) {
                            $data[$keyName] = $this->array2Str($config->$firstLevelKey[$keyAsArray[1]]);
                        } else {
                            $data[$keyName] = '';
                        }
                        if (is_array($default) && isset($default[$keyAsArray[1]])) {
                            $placeholders[$keyName] = $this->array2Str($default[$keyAsArray[1]]);
                        }
                        break;
                    case 3:
                        if (
                            isset($config->$firstLevelKey)
                            && isset($config->$firstLevelKey[$keyAsArray[1]])
                            && isset($config->$firstLevelKey[$keyAsArray[1]][$keyAsArray[2]])
                        ) {
                            $data[$keyName] = $this->array2Str($config->$firstLevelKey[$keyAsArray[1]][$keyAsArray[2]]);
                        } else {
                            $data[$keyName] = '';
                        }
                        if (is_array($default) && isset($default[$keyAsArray[1]][$keyAsArray[2]])) {
                            $placeholders[$keyName] = $this->array2Str($default[$keyAsArray[1]][$keyAsArray[2]]);
                        }
                        break;

                    default:
                        $data[$keyName] = '';
                        break;
                }
            }
        }

        return [$data, $placeholders, $associatedExtensions];
    }

    /**
     * convert $keys to array of arrays.
     *
     * @param array<array-key, mixed> $keys
     *
     * @return list<list<array-key>> $conertedKeys
     */
    private function convertKeysAsArray(array $keys): array
    {
        $convertedKeys = [];
        $isList = $this->arrayIsList($keys);
        foreach ($keys as $key => $subKey) {
            if (is_string($subKey)) {
                $convertedKeys[] = $isList ? [$subKey] : [$key, $subKey];
            } elseif (is_array($subKey)) {
                $result = $this->convertKeysAsArray($subKey);
                foreach ($result as $value) {
                    if ($isList) {
                        $convertedKeys[] = $value;
                    } else {
                        $newValue = $value;
                        array_unshift($newValue, $key);
                        $convertedKeys[] = $newValue;
                    }
                }
            }
        }

        return $convertedKeys;
    }

    /**
     * array to string.
     */
    private function array2Str(mixed $value): string
    {
        if (is_array($value)) {
            if (count($value) > 0 && $this->arrayIsList($value)) {
                $value = '['
                    . implode(
                        ',',
                        array_map(function ($v) {
                            return ($v === false) ? 'false' : (($v === true) ? 'true' : "'" . $v . "'");
                        }, $value)
                    )
                    . ']';
            } else {
                $value = '['
                    . implode(
                        ',',
                        array_map(function ($k, $v) {
                            return "'" . $k . "' => " . (($v === false) ? 'false' : (($v === true) ? 'true' : "'" . $v . "'"));
                        }, array_keys($value), array_values($value))
                    )
                    . ']';
            }
        } elseif (!is_string($value)) {
            try {
                $value = (($value === false) ? 'false' : (($value === true) ? 'true' : strval($value)));
            } catch (\Throwable $th) {
                $value = '';
            }
        }

        return $value;
    }

    /**
     * string to array if needed.
     *
     * @return array<array-key, mixed>|string|bool
     */
    private function strtoarray(string $value)
    {
        $val = trim($value);
        $matches = [];
        if (preg_match('/^\s*\[\s*(.*)\s*\]\s*$/', $val, $matches)) {
            $val = $matches[1];
            $lines = preg_split('/(?<=\'|"|true|false|[0-9])\s*,\s*(?=\'|"|true|false|[0-9])/', $val) ?: [];
            $result = [];
            foreach ($lines as $line) {
                $extract = explode('=>', $line);
                if (in_array(count($extract), [1, 2])) {
                    $key = null;
                    if (count($extract) == 2) {
                        $key = trim($extract[0]);
                        if (preg_match('/^\s*(?:\'|")\s*(.*)\s*(?:\'|")\s*$/', $key, $matches)) {
                            $key = $matches[1];
                        }
                        $val = trim($extract[1]);
                    } else {
                        $val = trim($extract[0]);
                    }
                    if (preg_match('/^\s*(?:\'|")\s*(.*)\s*(?:\'|")\s*$/', $val, $matches)) {
                        $val = $matches[1];
                    }
                    $val = ($val == 'true') ? true : (($val == 'false') ? false : $val);
                    if ($key !== null) {
                        $result[$key] = $val;
                    } else {
                        $result[] = $val;
                    }
                }
            }
            if (count($result) > 0) {
                return $result;
            }
        } else {
            $value = ($value == 'true') ? true : (($value == 'false') ? false : $value);
        }

        return $value;
    }

    /**
     * get help from translation.
     *
     * @return array<string, string>
     */
    private function getHelp(): array
    {
        $help = [];
        foreach ($this->convertKeysAsArray($this->getAuthorizedKeys()[0]) as $keyAsArray) {
            $length = count($keyAsArray);
            $firstLevelKey = $keyAsArray[0];
            $keyName = $firstLevelKey . ($length > 1 ? '[' . implode('][', array_slice($keyAsArray, 1)) . ']' : '');
            if (isset($GLOBALS['translations']['EDIT_CONFIG_HINT_' . $keyName])) {
                $help[$keyName] = _t('EDIT_CONFIG_HINT_' . $keyName);
            } elseif (isset($GLOBALS['translations']['EDIT_CONFIG_HINT_' . strtoupper($keyName)])) {
                $help[$keyName] = _t('EDIT_CONFIG_HINT_' . strtoupper($keyName));
            }
        }

        return $help;
    }
}
