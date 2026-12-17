<?php

namespace YesWiki\Content\Service;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Field\BazarField;
use YesWiki\Identity\Service\BotGuard;
use YesWiki\Render\Service\TemplateEngine;

/** Gives back what somebody wrote when they may not save it any more, so they can copy it. */
class UnsavedText
{
    private const NOT_WRITTEN = ['submit', 'valider', 'form_id', 'tag', 'previous', 'incomingurl', 'returnto', 'password_for_editing', 'csrf-token', 'share_author', 'from_template'];

    public function __construct(
        private readonly BotGuard $botGuard,
        private readonly ContentTypeResolver $contentTypes,
        private readonly TemplateEngine $templates,
    ) {
    }

    /** The refusal with the posted texts, null when the request was not saving anything. */
    public function of(Request $request, string $tag): ?string
    {
        $posted = $request->request;
        if (!$request->isMethod('POST') || !($posted->has('submit') || $posted->has('valider'))) {
            return null;
        }
        $labels = [PageBody::CONTENT => _t('UNSAVED_TEXT_BODY'), 'body' => _t('UNSAVED_TEXT_BODY')];
        foreach ($this->contentTypes->formForEditing($tag)['prepared'] ?? [] as $field) {
            if ($field instanceof BazarField && (string)$field->getPropertyName() !== '') {
                $labels += [(string)$field->getPropertyName() => (string)$field->getLabel()];
            }
        }

        $texts = [];
        foreach (array_diff_key($this->botGuard->withoutFields($posted->all()), array_flip(self::NOT_WRITTEN)) as $name => $value) {
            if (is_string($value) && trim($value) !== '' && isset($labels[$name])) {
                $texts[] = ['label' => $labels[$name], 'text' => $value];
            }
        }

        return $this->templates->render('@core/unsaved-text.twig', ['texts' => $texts]);
    }
}
