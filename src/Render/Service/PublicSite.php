<?php

namespace YesWiki\Render\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Kernel\Routing\ReservedTags;
use YesWiki\Render\SiteExport\WikiAddresses;

/** The static site this wiki is published as, named by `public_url`, and the address each thing of the wiki has there. */
class PublicSite
{
    private ?WikiAddresses $addresses = null;

    public function __construct(private readonly ParameterBagInterface $params)
    {
    }

    /** The address of the static site, without a trailing slash; '' when the wiki is read where it is written. */
    public function url(): string
    {
        return rtrim($this->text('public_url'), '/');
    }

    /** The base address other sites know this wiki by. */
    public function baseUrl(): string
    {
        return $this->url() === '' ? $this->text('base_url') : $this->url() . '/?';
    }

    /** Whether an address is one of the static site. */
    public function holds(string $address): bool
    {
        return $this->url() !== '' && str_starts_with($address . '/', $this->url() . '/');
    }

    /** Where the static site has what an address of the wiki leads to, its home when it has no such thing; any other address is given back. */
    public function addressOf(string $address): string
    {
        if ($this->url() === '' || $this->holds($address)) {
            return $address;
        }
        $addresses = $this->addresses();
        $read = $addresses->read(preg_match('~^[\w-]+(#|$)~u', $address) === 1 ? '?' . $address : $address);
        if ($read === null) {
            return $address;
        }
        $fragment = $read['fragment'] === '' ? '' : '#' . $read['fragment'];
        if (isset($read['file'])) {
            return $addresses->inFull($addresses->of($read['file'])) . $fragment;
        }
        [$tag, $method] = explode('/', $read['route'] ?? '', 2) + [1 => ''];
        if (ReservedTags::isReserved($tag) || !in_array($method, ['', 'show', 'iframe'], true)) {
            return $this->url() . '/';
        }

        return $addresses->inFull($addresses->of($addresses->pageFile($tag, $addresses->languages()[0]))) . $fragment;
    }

    /** A text or a piece of HTML whose addresses of the wiki lead to the static site. */
    public function rewrite(string $text): string
    {
        if ($this->url() === '') {
            return $text;
        }
        $text = (string)preg_replace_callback(
            '~\b(href|src)=(["\'])(.*?)\2~i',
            fn (array $found): string => $found[1] . '=' . $found[2] . htmlspecialchars($this->addressOf(html_entity_decode($found[3], ENT_QUOTES | ENT_HTML5)), ENT_QUOTES) . $found[2],
            $text
        );

        return (string)preg_replace_callback($this->addresses()->pattern(), fn (array $found): string => $this->addressOf($found[0]), $text);
    }

    /**
     * An object ready to be sent, every text it holds rewritten.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    public function rewriteAll(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            $value = is_string($value) ? $this->rewrite($value) : $value;
        });

        return $data;
    }

    private function addresses(): WikiAddresses
    {
        return $this->addresses ??= new WikiAddresses(
            [[$this->text('base_url'), $this->params->has('rewrite_mode') && filter_var($this->params->get('rewrite_mode'), FILTER_VALIDATE_BOOLEAN)]],
            $this->text('root_page') ?: 'PagePrincipale',
            $this->url(),
            [$this->text('default_language') ?: 'fr']
        );
    }

    private function text(string $name): string
    {
        $value = $this->params->has($name) ? $this->params->get($name) : '';

        return is_string($value) ? $value : '';
    }
}
