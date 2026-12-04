<?php

// Links the style sheets of the page: bootstrap when the theme has none, YesWiki base, the theme style bundled with its imports, its preset, Font Awesome and the custom ones.

use YesWiki\Core\Service\AssetsManager;
use YesWiki\Core\Service\ThemeManager;

$themeManager = $this->services->get(ThemeManager::class);
$favoriteStyle = $themeManager->getFavoriteStyle();
if (!strstr($favoriteStyle, 'bootstrap.') && !strstr($favoriteStyle, 'bs.')) {
    echo $this->LinkCSSFile('styles/vendor/bootstrap/css/bootstrap.min.css');
}

echo $this->LinkCSSFile('styles/yeswiki-base.css');

$favoritePreset = $themeManager->getFavoritePreset();
$presetsActivated = !empty($themeManager->getTemplates()[$themeManager->getFavoriteTheme()]['presets']) && !empty($favoritePreset);
if ($presetsActivated) {
    $custom_prefix = ThemeManager::CUSTOM_CSS_PRESETS_PREFIX;
    $presetIsCustom = (substr($favoritePreset, 0, strlen($custom_prefix)) == $custom_prefix);
    if (!$presetIsCustom) {
        $presetFile = 'themes/' . $themeManager->getFavoriteTheme() . '/presets/' . $favoritePreset;
    } else {
        $presetFile = ThemeManager::CUSTOM_CSS_PRESETS_PATH . '/' . substr($favoritePreset, strlen($custom_prefix));
    }
}

$styleFile = 'themes/' . $themeManager->getFavoriteTheme() . '/styles/' . $favoriteStyle;
if (file_exists('custom/' . $styleFile)) {
    $styleFile = 'custom/' . $styleFile;
}
if ($presetsActivated && !$presetIsCustom && file_exists('custom/' . $presetFile)) {
    $presetFile = 'custom/' . $presetFile;
}

if ($favoriteStyle != 'none') {
    if (substr($favoriteStyle, -4, 4) == '.css') {
        echo $this->services->get(AssetsManager::class)->LinkBundledCSSFile($styleFile, 'id="mainstyle" data-style="' . htmlspecialchars($styleFile) . '"');
    }
}

if (($favoriteStyle != 'none')
    && $presetsActivated
    && substr($favoritePreset, -4, 4) == '.css'
) {
    echo $this->LinkCSSFile($presetFile);
}

if (empty($this->config['fontawesome']) || $this->config['fontawesome'] != '0') {
    echo $this->LinkCSSFile('styles/vendor/fontawesome/css/all.min.css');
}

$othercss = $this->GetParameter('othercss');
if (!empty($othercss)) {
    $tabcss = explode(',', $othercss);
    foreach ($tabcss as $cssfile) {
        $style = 'themes/' . $themeManager->getFavoriteTheme() . '/styles/' . $cssfile;
        if (file_exists('custom/' . $style)) {
            $style = 'custom/' . $style;
        }
        $this->AddCSSFile($style);
    }
}

$customCssPath = 'custom/styles';
$customCssDir = is_dir($customCssPath) ? opendir($customCssPath) : false;
while ($customCssDir && ($file = readdir($customCssDir)) !== false) {
    if (substr($file, -4, 4) == '.css') {
        $this->AddCSSFile($customCssPath . '/' . $file);
    }
}

$favoriteBackgroundImage = $themeManager->getFavoriteBackgroundImage();
if (!empty($favoriteBackgroundImage)) {
    $imgextension = strtolower(substr($favoriteBackgroundImage, -4, 4));
    if ($imgextension == '.jpg') {
        $this->AddCSS(<<<CSS
            body {
                background-image: url("files/backgrounds/$favoriteBackgroundImage");
                background-repeat:no-repeat;
                height:100%;
                -webkit-background-size:cover;
                -moz-background-size:cover;
                -o-background-size:cover;
                background-size:cover;
                background-attachment:fixed;
                background-clip:border-box;
                background-origin:padding-box;
                background-position:center center;
            }
        CSS);
    } elseif ($imgextension == '.png') {
        $this->AddCSS(<<<CSS
            body {
                background-image: url("files/backgrounds/$favoriteBackgroundImage");
            }
        CSS);
    }
}
