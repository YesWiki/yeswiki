<?php

namespace YesWiki\Content\Service;

use YesWiki\Content\Field\MapField;
use YesWiki\Kernel\Service\UrlFormatter;

/** The download formats a list offers, each carrying the search it was made from. */
class ExportLinks
{
    public function __construct(
        private readonly UrlFormatter $urlFormatter,
        private readonly IcalFormatter $icalFormatter,
    ) {
    }

    /**
     * @param array<string, mixed>  $form
     * @param array<string, string> $params the query to carry: keywords, order, field
     *
     * @return list<array{label: string, href: string, icon: string}>
     */
    public function forForm(array $form, array $params = []): array
    {
        $key = (string)$form['id'];
        $params = array_filter($params, static fn (string $value): bool => $value !== '');

        $links = [
            $this->link('BAZ_RSS', $this->urlFormatter->href('', 'api/entries/rss', ['id' => $key] + $params, false), 'rss'),
            $this->link('CSV', $this->urlFormatter->href('forms/' . $key . '/entries/csv', 'api', $params, false)),
            $this->link('JSON', $this->urlFormatter->href('forms/' . $key . '/entries', 'api', $params, false)),
        ];
        if (!empty($form['sem_template'])) {
            $links[] = $this->link('JSON-LD', $this->urlFormatter->href('forms/' . $key . '/entries/json-ld', 'api', $params, false));
        }
        if (array_filter($form['prepared'], fn ($field) => $field instanceof MapField) !== []) {
            $links[] = $this->link('GeoJSON', $this->urlFormatter->href('forms/' . $key . '/entries/geojson', 'api', $params, false));
        }
        if ($this->icalFormatter->isICALForm($form)) {
            $links[] = $this->link('iCal', $this->urlFormatter->href('forms/' . $key . '/entries/ical', 'api', $params, false));
        }
        if ($form['activitypub_enable'] === '1') {
            $links[] = $this->link('ActivityPub', '/actors/' . $key);
        }

        return $links;
    }

    /**
     * Every form's entries at once, which is what a search across the wiki can offer.
     *
     * @param array<string, string> $params
     *
     * @return list<array{label: string, href: string, icon: string}>
     */
    public function forEntries(array $params = []): array
    {
        $params = array_filter($params, static fn (string $value): bool => $value !== '');

        return [
            $this->link('BAZ_RSS', $this->urlFormatter->href('', 'api/entries/rss', $params, false), 'rss'),
            $this->link('CSV', $this->urlFormatter->href('entries/csv', 'api', $params, false)),
            $this->link('JSON', $this->urlFormatter->href('entries', 'api', $params, false)),
        ];
    }

    /** @return array{label: string, href: string, icon: string} */
    private function link(string $label, string $href, string $icon = ''): array
    {
        return ['label' => str_starts_with($label, 'BAZ_') ? _t($label) : $label, 'href' => $href, 'icon' => $icon];
    }
}
