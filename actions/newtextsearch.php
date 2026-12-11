<?php

/**
 * {{newtextsearch}}: searches the pages and entries, and shows an excerpt around each match.
 */

use YesWiki\Bazar\Controller\EntryController;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\SearchManager;
use YesWiki\Core\Service\DbService;
use YesWiki\Core\Service\PageManager;

$label = $this->GetParameter('label', _t('WHAT_YOU_SEARCH') . '&nbsp;: ');
$size = $this->GetParameter('size', '40');
$button = $this->GetParameter('button', _t('SEARCH'));
$phrase = $this->GetParameter('phrase', false);
$separator = $this->GetParameter('separator', false);
$prefixe = $this->config['table_prefix'];
$user = $this->GetUser();
$maxDisplayedPages = 25;

$entryController = $this->services->get(EntryController::class);
$entryManager = $this->services->get(EntryManager::class);
$formManager = $this->services->get(FormManager::class);

$paramPhrase = htmlspecialchars($phrase, ENT_COMPAT, YW_CHARSET);
if (!$phrase && isset($_GET['phrase'])) {
    $phrase = htmlspecialchars($_GET['phrase'], ENT_COMPAT, YW_CHARSET);
}

if (!$paramPhrase) {
    echo $this->FormOpen('', '', 'get');
    echo '<div class="input-prepend input-group input-group-lg">
          <span class="add-on input-group-addon"><i class="fa fa-search icon-search"></i></span>
          <input name="phrase" type="text" class="form-control" placeholder="' . (($label) ? $label : '') . '" size="', $size, '" value="', $phrase, '" >
          <span class="input-group-btn">
          <input type="submit" class="btn btn-primary btn-lg" value="', $button, '" />
          </span>
          </div>
          <span class="">
          <small>' . htmlspecialchars(_t('NEWTEXTSEARCH_HINT')) . '</small>
          </span><!-- /input-group --><br>';
    echo "\n", $this->FormClose();
}

if (!function_exists('displayNewSearchResult')) {
    function displayNewSearchResult($string, $phrase, $needles = [])
    {
        $string = strip_tags($string);
        $query = trim(str_replace(['+', '?', '*'], [' ', ' ', ' '], $phrase));
        $qt = explode(' ', $query);
        $num = count($qt);
        $cc = ceil(154 / $num);
        $string_re = '';
        foreach ($needles as $needle => $result) {
            if (preg_match('/' . $needle . '/i', $string, $matches)) {
                $tab = preg_split('/(' . $matches[0] . ')/iu', $string, 2, PREG_SPLIT_DELIM_CAPTURE);
                if (count($tab) > 1) {
                    $avant = strip_tags(mb_substr($tab[0], -$cc, $cc));
                    $apres = strip_tags(mb_substr($tab[2], 0, $cc));
                    $string_re .= '<p style="margin-top:0;margin-left:1rem;"><i style="color:silver;">[…]</i>' . $avant . '<b>' . $tab[1] . '</b>' . $apres . '<i style="color:silver;">[…]</i></p> ';
                }
            }
        }
        if (empty($string_re)) {
            for ($i = 0; $i < $num; $i++) {
                $tab[$i] = preg_split("/($qt[$i])/iu", $string, 2, PREG_SPLIT_DELIM_CAPTURE);
                if (is_array($tab[$i]) && count($tab[$i]) > 1) {
                    $avant[$i] = strip_tags(mb_substr($tab[$i][0], -$cc, $cc));
                    $apres[$i] = strip_tags(mb_substr($tab[$i][2], 0, $cc));
                    $string_re .= '<p style="margin-top:0;margin-left:1rem;"><i style="color:silver;">[…]</i>' . $avant[$i] . '<b>' . $tab[$i][1] . '</b>' . $apres[$i] . '<i style="color:silver;">[…]</i></p> ';
                }
            }
        }

        return $string_re;
    }
}

if ($phrase) {
    $formManager = $this->services->get(FormManager::class);
    $forms = $formManager->getAll();
    $searchManager = $this->services->get(SearchManager::class);
    $dbService = $this->services->get(DbService::class);
    $needles = $searchManager->searchWithLists(str_replace(['*', '?'], ['', '_'], $phrase), $forms);
    $requeteSQLForList = '';
    if (!empty($needles)) {
        $first = true;
        foreach ($needles as $needle => $results) {
            if (!empty($results)) {
                if ($first) {
                    $first = false;
                } else {
                    $requeteSQLForList .= ' AND ';
                }
                $requeteSQLForList .= '(';
                $requeteSQLForList .= 'body REGEXP \'' . $dbService->escape($needle) . '\'';
                foreach ($results as $result) {
                    $requeteSQLForList .= ' OR ';
                    $escapedPropertyName = $dbService->escape(str_replace('_', '\\_', $result['propertyName']));
                    $escapedKey = $dbService->escape($result['key']);
                    if (!$result['isCheckBox']) {
                        $requeteSQLForList .= ' body LIKE \'%"' . $escapedPropertyName . '":"' . $escapedKey . '"%\'';
                    } else {
                        $requeteSQLForList .= ' body REGEXP \'"' . $escapedPropertyName . '":(' .
                            '"' . $escapedKey . '"' .
                            '|"[^"]*,' . $escapedKey . '"' .
                            '|"' . $escapedKey . ',[^"]*"' .
                            '|"[^"]*,' . $escapedKey . ',[^"]*"' .
                            ')\'';
                    }
                }
                $requeteSQLForList .= ')';
            }
        }
    }
    if (!empty($requeteSQLForList)) {
        $requeteSQLForList = ' OR (' . $requeteSQLForList . ') ';
    }

    $phraseFormatted = str_replace(['*', '?'], ['%', '_'], $phrase);
    $phraseFormatted = $dbService->escape($phraseFormatted);

    $resultat = $this->services->get(PageManager::class)->searchReadable("body LIKE \"%{$phraseFormatted}%\"{$requeteSQLForList}", 100);

    if ($resultat) {
        $js = $GLOBALS['js'] ?? '';
        if (empty($separator)) {
            echo $this->Format('---- --- **' . _t('SEARCH_RESULTS') . ' [""' . $phrase . '""] :---**');
            echo '<ol>';
            $counter = 0;
            foreach ($resultat as $i => $page) {
                if ($this->HasAccess('read', $page['tag'])) {
                    $lien = $this->ComposeLinkToPage($page['tag']);
                    echo '<li><h4 style="margin-bottom:0.2rem;">', $lien, '</h4>';
                    $extract = '';
                    if ($counter < $maxDisplayedPages) {
                        if ($entryManager->isEntry($page['tag'])) {
                            $renderedEntry = $entryController->view($page['tag'], '', false);
                            $extract = displayNewSearchResult($renderedEntry, $phrase, $needles);
                        }
                        if ($formManager->isFormPage($page['tag'])) {
                            $extract = htmlspecialchars(strip_tags($formManager->getOne($page['tag'])['bn_description'] ?? ''), ENT_COMPAT, YW_CHARSET);
                        } elseif (empty($extract)) {
                            $extract = displayNewSearchResult($this->Format($page['body'], 'wakka', $page['tag']), $phrase, $needles);
                        }
                        $counter++;
                    }
                    echo $extract . "</li>\n";
                }
            }
            echo '</ol>';
        } else {
            $separator = htmlspecialchars($separator, ENT_COMPAT, YW_CHARSET);
            echo '<p>' . _t('SEARCH_RESULT_OF') . ' "', htmlspecialchars($phrase, ENT_COMPAT, YW_CHARSET), '"&nbsp;: ';
            foreach ($resultat as $i => $line) {
                if ($this->HasAccess('read', $line['tag'])) {
                    echo (($i > 0) ? $separator : '') . $this->ComposeLinkToPage($line['tag']);
                }
            }
            echo '</p>', "\n";
        }
        $GLOBALS['js'] = $js;
    } else {
        echo $this->Format('---- --- **' . _t('NO_SEARCH_RESULT') . '.**');
    }
}
