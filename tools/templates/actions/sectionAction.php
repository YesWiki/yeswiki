<?php

use YesWiki\Core\Service\RestrictedBlocks;
use YesWiki\Core\YesWikiAction;

class SectionAction extends YesWikiAction
{
    public function run()
    {
        $bgcolor = $this->arguments['bgcolor'] ?? '';
        $patternreverse = ($this->arguments['patternreverse'] ?? false) == 'true';
        $patternId = $this->arguments['pattern'] ?? '';
        $patternbg = $patternreverse ? 'var(--main-bg-color)' : $bgcolor;
        $patterncolor = $patternreverse ? $bgcolor : 'var(--main-bg-color)';
        $patternborder = false;

        switch ($patternId) {
            case 'border-solid':
            case 'border-dashed':
            case 'border-dotted':
                $patternborder = true;
                $pattern = <<<css
                    border-color: $bgcolor;
                    background-color: var(--main-bg-color);
                css;
                break;
            case 'point':
                $pattern = <<<css
                    background-image: radial-gradient($patterncolor 2.5px, transparent 2.5px);
                    background-size: 31px 31px;
                css;
                break;
            case 'point2':
                $pattern = <<<css
                    background-image: radial-gradient($patterncolor 2px, transparent 2px), radial-gradient($patterncolor 2px, transparent 2px);
                    background-size: 25px 25px;
                    background-position: 0 0, 12.5px 12.5px;
                css;
                break;
            case 'cross':
                $pattern = <<<css
                    background: radial-gradient(circle, transparent 20%, $patternbg 30%, $patternbg 70%, transparent 70%, transparent) 0% 0% / 30px 30px, radial-gradient(circle, transparent 20%, $patternbg 40%, $patternbg 75%, transparent 70%, transparent) 30px 30px / 30px 30px, linear-gradient($patterncolor 2px, transparent 2px) 0px -1px / 30px 30px, linear-gradient(90deg, $patterncolor 2px, $patternbg 2px) -1px 0px / 30px 30px $patternbg;
                    background-position-y: 7px;
                css;
                break;
            case 'cross2':
                $pattern = <<<css
                    background: radial-gradient(circle, transparent 20%, $patternbg 20%, $patternbg 80%, transparent 80%, transparent) 0% 0% / 46px 46px, radial-gradient(circle, transparent 20%, $patternbg 20%, $patternbg 80%, transparent 80%, transparent) 23px 23px / 46px 46px, linear-gradient($patterncolor 2px, transparent 2px) 0px -1px / 23px 23px, linear-gradient(90deg, $patterncolor 2px, $patternbg 2px) -1px 0px / 23px 23px $patternbg;
                css;
                break;
            case 'zigzag':
                $pattern = <<<css
                    background: linear-gradient(135deg, $patterncolor 25%, transparent 25%) -10px 0, linear-gradient(225deg, $patterncolor 25%, transparent 25%) -10px 0, linear-gradient(315deg, $patterncolor 25%, transparent 25%), linear-gradient(45deg, $patterncolor 25%, transparent 25%);
                    background-size: 20px 20px;
                css;
                break;
            case 'diagonal':
                $pattern = <<<css
                    background-image: repeating-linear-gradient(45deg, $patterncolor 0, $patterncolor 3.5px, transparent 0, transparent 50%);
                    background-size: 18px 18px;
                css;
                break;
            default:
                $pattern = '';
                break;
        }
        if ($pattern && !$patternborder) {
            $pattern .= <<<css
            background-color: $patternbg !important;
            background-repeat: repeat;
        css;
        }

        ob_start();
        $file = $this->arguments['file'] ?? '';
        $height = $this->cssHeight($this->arguments['height'] ?? '');
        $backgroundimg = true;
        if (empty($file) && empty($bgcolor)) {
            $bgcolor = false;
            $backgroundimg = false;
        }

        if (!empty($file)) {
            if (!class_exists('attach')) {
                include 'tools/attach/libs/attach.lib.php';
            }
            $att = new attach($this->wiki);

            if (!$att->isPicture($file)) {
                echo '<div class="alert alert-danger"><strong>' . _t('ATTACH_ACTION_BACKGROUNDIMAGE') . '</strong> : '
                    . _t('ATTACH_PARAM_FILE_MUST_BE_IMAGE') . '.</div>' . "\n";

                return;
            }
            $width = $this->arguments['width'] ?? '';
            if (empty($width)) {
                $width = 1920;
            }

            $att->file = $file;
            $att->desc = 'background image ' . $file;
            $att->height = preg_match('/^(\d+)(px)?$/', $height ?? '', $pixels) ? $pixels[1] : '';
            $att->width = $width;
            $fullFilename = $att->GetReadableFullFilename() ?: null;
        }

        $class = $this->arguments['class'] ?? '';

        $id = $this->arguments['id'] ?? '';

        $data = $this->getService(YesWiki\Templates\Service\Utils::class)->getDataParameter();

        $pagetag = $this->wiki->GetPageTag();

        if ($this->check_end_elem('section')) {
            $role = $this->arguments['visibility'] ?? '';
            $role = empty($role) ? $role : str_replace('\\n', "\n", $role);
            $visible = !$role || $this->wiki->CheckACL($role, null, false);
            $marker = $this->getService(RestrictedBlocks::class)->enter($visible);
            if (!$visible) {
                ob_end_clean();

                return $marker;
            }
            $class = ($backgroundimg || $patternborder ? 'background-image' : '')
                . ($patternId && !$patternborder ? ' with-bg-pattern' : '')
                . ($patternborder ? ' pattern-border' : '')
                . " pattern-$patternId"
                . (!empty($class) ? ' ' . $class : '');

            echo '<!-- start of section -->
    <section' . (!empty($id) ? ' id="' . $id . '"' : '') . ' class="' . $class . '" data-file="' . $file . '" style="'
                . (!empty($bgcolor) && !$patternborder ? 'background-color:' . $bgcolor . '; ' : '')
                . ($height !== null ? 'height:' . $height . '; ' : '')
                . (!empty($pattern) ? $pattern : '')
                . (isset($fullFilename) ? 'background-image:url(' . $fullFilename . ');' : '') . '"'
            ;
            if (is_array($data)) {
                foreach ($data as $key => $value) {
                    echo ' data-' . $key . '="' . $value . '"';
                }
            }
            echo '>' . "\n";

            $nocontainer = $this->arguments['nocontainer'] ?? '';
            if (empty($nocontainer)) {
                echo '<div class="container">' . "\n";
            } else {
                echo '<div>';
            }
            if (isset($fullFilename) and (!file_exists($fullFilename) or $fullFilename == '')) {
                $att->showFileNotExits();
            }
        } else {
            echo $this->generate_error_msg('section');
        }
        $section = ob_get_contents();
        ob_end_clean();

        return $section;
    }

    /** A CSS length from the height parameter, pixels when no unit is given, null when it is not a length. */
    private function cssHeight(string $height): ?string
    {
        $height = strtolower(str_replace(' ', '', $height));
        if (!preg_match('/^(\d+(?:\.\d+)?)(px|r?em|[sdl]?vh|%)?$/', $height, $parts)) {
            return null;
        }

        return $parts[1] . (($parts[2] ?? '') ?: 'px');
    }

    public function end(): string
    {
        if (!$this->check_end_elem('section')) {
            return '</div></section><!-- end of section -->';
        }

        return $this->getService(RestrictedBlocks::class)->leave() ?? '</div></section><!-- end of section -->';
    }
}
