<?php

declare(strict_types=1);

namespace Drupal\cove_custom\DxprMigration;

use Drupal\Component\Utility\Html;

/**
 * Turns DXPR page HTML into component specs; fails on any unhandled element.
 */
final class DxprPageParser {

  /**
   * Wrappers that carry no content of their own.
   */
  private const WRAPPERS = ['az_section', 'az_row', 'az_column'];

  /**
   * Pages to migrate: old nid => page key and new landing page uuid.
   */
  public const PAGES = [
    18405 => ['key' => 'home', 'uuid' => '6f2b8c1e-4d3a-4b7e-9c51-0a8e2f6d1b01'],
    18406 => ['key' => 'editions', 'uuid' => '6f2b8c1e-4d3a-4b7e-9c51-0a8e2f6d1b02'],
    20436 => ['key' => 'institutional', 'uuid' => '6f2b8c1e-4d3a-4b7e-9c51-0a8e2f6d1b03'],
    21543 => ['key' => 'supporting', 'uuid' => '6f2b8c1e-4d3a-4b7e-9c51-0a8e2f6d1b04'],
    22898 => ['key' => 'faq', 'uuid' => '6f2b8c1e-4d3a-4b7e-9c51-0a8e2f6d1b05'],
  ];

  /**
   * The page being parsed.
   */
  private \DOMDocument $dom;

  /**
   * XPath on the page being parsed.
   */
  private \DOMXPath $xpath;

  /**
   * Elements consumed by the current page, keyed by node path.
   *
   * @var array<string, true>
   */
  private array $consumed = [];

  /**
   * Parses one page body into a list of component specs.
   *
   * @return array<int, array<string, mixed>>
   *   One spec per paragraph, in display order.
   *
   * @throws \Drupal\cove_custom\DxprMigration\DxprMigrationException
   *   When the page does not have the expected structure.
   */
  public function parse(string $key, string $html): array {
    $this->dom = Html::load($html);
    $this->xpath = new \DOMXPath($this->dom);
    $this->consumed = [];
    $this->assertNothingHidden($key);

    $sections = self::elements($this->xpath, '//*[@data-azb="az_section"]');
    $components = match ($key) {
      'home' => $this->parseHome($sections),
      'editions' => $this->parseEditions($sections),
      'institutional' => $this->parseInstitutional($sections),
      'supporting' => $this->parseSupporting($sections),
      'faq' => $this->parseFaq($sections),
      default => throw new DxprMigrationException("Unknown page key $key."),
    };
    $this->assertAllConsumed($key);
    return $components;
  }

  /**
   * Home: hero, card grid, latest editions carousel, search.
   *
   * @param \DOMElement[] $sections
   *   The page sections.
   *
   * @return array<int, array<string, mixed>>
   *   The component specs.
   */
  private function parseHome(array $sections): array {
    $this->assertSectionCount('home', $sections, 4);
    [$hero, $cards, $latest, $search] = $sections;

    $this->assertSignature('home hero', $hero, '/^az_text$/');
    $hero_text = $this->only($hero, 'az_text');
    $hero_title = $this->headingText($hero_text);
    $components[] = [
      'type' => 'hero',
      'title' => $hero_title,
      'text' => $this->paragraphsAsPlainHtml($hero_text),
      'image' => $this->imageFromUrl($hero->getAttribute('data-azat-bg_image'), $hero_title),
      'height' => $hero->getAttribute('data-azat-fullheight') === 'yes' ? 'full' : 'auto',
      'parallax' => $hero->getAttribute('data-azat-effect') === 'parallax',
    ];

    $this->assertSignature('home cards', $cards, '/^az_text(,az_image,az_text,az_button)+$/');
    $components[] = [
      'type' => 'text',
      'background' => 'white',
      'html' => $this->textHtml($this->first($cards, 'az_text')),
    ];
    $items = [];
    foreach ($this->children($cards, 'az_column') as $column) {
      $text = $this->only($column, 'az_text');
      $title = $this->headingText($text, 'h3');
      $button = $this->only($column, 'az_button');
      $items[] = [
        'title' => $title,
        'text' => $this->innerHtmlWithoutFirstHeading($text, 'h3'),
        'image' => $this->imageFromElement($this->only($column, 'az_image'), $title),
        'link' => [
          'uri' => $this->linkUri($button->getAttribute('data-azat-link')),
          'title' => $button->getAttribute('data-azat-title'),
        ],
      ];
    }
    $components[] = [
      'type' => 'grid',
      'columns' => count($items),
      'background' => 'white',
      'items' => $items,
    ];

    $this->assertSignature('home latest', $latest, '/^az_text,az_carousel(,az_slide,az_view-frontpage_slider-block_\d)+$/');
    $intro = $this->only($latest, 'az_text');
    $this->ignoreAll($latest, ['az_carousel', 'az_slide']);
    foreach (self::elements($this->xpath, './/*[starts-with(@data-azb, "az_view-frontpage_slider-")]', $latest) as $view) {
      $this->consume($view);
    }
    $intro_html = $this->paragraphsAsPlainHtml($intro);
    $components[] = [
      'type' => 'embed',
      'embed' => 'latest_editions',
      'background' => 'light',
      'title' => $this->headingText($intro),
      'intro' => $intro_html === '' ? NULL : $intro_html,
    ];

    $this->assertSignature('home search', $search, '/^az_text,az_block-search_form_block$/');
    $this->consume($this->only($search, 'az_block-search_form_block'));
    $components[] = [
      'type' => 'embed',
      'embed' => 'search',
      'background' => 'teal',
      'title' => $this->headingText($this->only($search, 'az_text')),
      'intro' => NULL,
    ];
    return $components;
  }

  /**
   * Editions: the editions view with teaser tiles.
   *
   * @param \DOMElement[] $sections
   *   The page sections.
   *
   * @return array<int, array<string, mixed>>
   *   The component specs.
   */
  private function parseEditions(array $sections): array {
    $this->assertSectionCount('editions', $sections, 1);
    $this->assertSignature('editions', $sections[0], '/^az_view-editions_home-page_1$/');
    $this->consume($this->only($sections[0], 'az_view-editions_home-page_1'));
    return [['type' => 'embed', 'embed' => 'editions_teaser', 'background' => NULL, 'title' => NULL, 'intro' => NULL]];
  }

  /**
   * Institutional subscribers: text and video, then two titled grids.
   *
   * @param \DOMElement[] $sections
   *   The page sections.
   *
   * @return array<int, array<string, mixed>>
   *   The component specs.
   */
  private function parseInstitutional(array $sections): array {
    $this->assertSectionCount('institutional', $sections, 4);
    [$empty, $intro, $saml, $oauth] = $sections;

    if (trim($empty->textContent) !== '' || self::elements($this->xpath, './/*[@data-azb]', $empty) !== []) {
      throw new DxprMigrationException('institutional: the first section is expected to be empty.');
    }

    $this->assertSignature('institutional intro', $intro, '/^az_text,az_video,az_text$/');
    $texts = $this->children($intro, 'az_text');
    $video = $this->only($intro, 'az_video');
    $components = [
      ['type' => 'text', 'background' => NULL, 'html' => $this->textHtml($texts[0])],
      ['type' => 'video', 'url' => $this->youtubeUrl($video->getAttribute('data-azat-link'))],
      [
        'type' => 'text',
        'background' => NULL,
        'html' => $this->textHtml($texts[1], $this->spacing($intro, 'padding-bottom|margin-bottom')),
      ],
    ];

    foreach (['institutional saml' => $saml, 'institutional oauth' => $oauth] as $label => $section) {
      $this->assertSignature($label, $section, '/^az_text(,az_text,az_image)+$/');
      $texts = $this->children($section, 'az_text');
      $heading = array_shift($texts);
      $images = $this->children($section, 'az_image');
      // The grid ignores item margins, so the first one moves to the heading.
      $first_margin = isset($texts[0]) ? $this->spacing($texts[0], 'margin-top') : [];
      $components[] = [
        'type' => 'text',
        'background' => NULL,
        'html' => $this->textHtml($heading, str_replace('margin-top', 'margin-bottom', $first_margin)),
      ];
      $items = [];
      foreach ($texts as $index => $text) {
        $name = trim($text->textContent);
        $items[] = [
          'title' => $name,
          'image' => $this->imageFromElement($images[$index], $name),
          'link' => ['uri' => $this->linkUri($images[$index]->getAttribute('data-azat-link'))],
        ];
      }
      $components[] = ['type' => 'title_image_list', 'columns' => NULL, 'background' => NULL, 'items' => $items];
    }
    return $components;
  }

  /**
   * Supporting institutions: text and a logo grid.
   *
   * @param \DOMElement[] $sections
   *   The page sections.
   *
   * @return array<int, array<string, mixed>>
   *   The component specs.
   */
  private function parseSupporting(array $sections): array {
    $this->assertSectionCount('supporting', $sections, 1);
    $this->assertSignature('supporting', $sections[0], '/^az_text(,az_image)+$/');
    $items = [];
    foreach ($this->children($sections[0], 'az_image') as $image) {
      $uri = $this->linkUri($image->getAttribute('data-azat-link'));
      $items[] = [
        'title' => NULL,
        'image' => $this->imageFromElement($image, $this->hostLabel($uri)),
        'link' => ['uri' => $uri],
      ];
    }
    return [
      [
        'type' => 'text',
        'background' => NULL,
        // The DXPR row overlaps the logos by 60px, the logo grid has 30.
        'html' => $this->textHtml($this->only($sections[0], 'az_text'), ['margin-bottom:-30px']),
      ],
      ['type' => 'logo_list', 'columns' => 2, 'background' => NULL, 'items' => $items],
    ];
  }

  /**
   * FAQ: one accordion.
   *
   * @param \DOMElement[] $sections
   *   The page sections.
   *
   * @return array<int, array<string, mixed>>
   *   The component specs.
   */
  private function parseFaq(array $sections): array {
    $this->assertSectionCount('faq', $sections, 1);
    $this->assertSignature('faq', $sections[0], '/^az_accordion(,az_toggle,az_text)+$/');
    $this->consume($this->only($sections[0], 'az_accordion'));
    $items = [];
    foreach ($this->children($sections[0], 'az_toggle') as $toggle) {
      $this->consume($toggle);
      $question = trim($toggle->getAttribute('data-azat-title'));
      if ($question === '') {
        throw new DxprMigrationException('faq: a question has no title.');
      }
      $items[] = ['question' => $question, 'answer' => $this->innerHtml($this->only($toggle, 'az_text'))];
    }
    return [['type' => 'accordion', 'items' => $items]];
  }

  /**
   * Fails when DXPR hides an element, since it would show up once migrated.
   */
  private function assertNothingHidden(string $key): void {
    foreach (self::elements($this->xpath, '//*[@data-azb]') as $element) {
      $style = strtolower(str_replace(' ', '', $element->getAttribute('style')));
      $class = $element->getAttribute('class');
      if (str_contains($style, 'display:none') || preg_match('/(^|\s)(hidden(-[a-z]+)?|d(-[a-z]{2})?-none)(\s|$)/', $class)) {
        throw new DxprMigrationException("$key: element {$element->getAttribute('data-azb')} is hidden in DXPR, decide what to do with it.");
      }
    }
  }

  /**
   * Fails when a page has more or fewer sections than expected.
   *
   * @param string $label
   *   The page label for the message.
   * @param \DOMElement[] $sections
   *   The page sections.
   * @param int $count
   *   The expected count.
   */
  private function assertSectionCount(string $label, array $sections, int $count): void {
    if (count($sections) !== $count) {
      throw new DxprMigrationException(sprintf('%s: %d sections expected, %d found.', $label, $count, count($sections)));
    }
    foreach ($sections as $section) {
      $this->consume($section);
    }
  }

  /**
   * Fails when the content elements of a section do not match a pattern.
   */
  private function assertSignature(string $label, \DOMElement $section, string $pattern): void {
    $types = [];
    foreach (self::elements($this->xpath, './/*[@data-azb]', $section) as $element) {
      $type = $element->getAttribute('data-azb');
      if (in_array($type, self::WRAPPERS, TRUE)) {
        $this->consume($element);
        continue;
      }
      $types[] = $type;
    }
    $signature = implode(',', $types);
    if (!preg_match($pattern, $signature)) {
      throw new DxprMigrationException("$label: unexpected structure \"$signature\".");
    }
  }

  /**
   * Fails when an element of the page was neither migrated nor ignored.
   */
  private function assertAllConsumed(string $key): void {
    foreach (self::elements($this->xpath, '//*[@data-azb]') as $element) {
      if (!isset($this->consumed[$element->getNodePath()])) {
        throw new DxprMigrationException("$key: element {$element->getAttribute('data-azb')} ({$element->getAttribute('id')}) is not migrated.");
      }
    }
  }

  /**
   * Marks an element as migrated.
   */
  private function consume(\DOMElement $element): void {
    $this->consumed[$element->getNodePath()] = TRUE;
  }

  /**
   * Marks every element of the given types in a section as handled.
   *
   * @param \DOMElement $section
   *   The section.
   * @param string[] $types
   *   The data-azb types.
   */
  private function ignoreAll(\DOMElement $section, array $types): void {
    foreach ($types as $type) {
      foreach ($this->children($section, $type) as $element) {
        $this->consume($element);
      }
    }
  }

  /**
   * Returns the elements of a type inside a context, consumed.
   *
   * @return \DOMElement[]
   *   The elements, in document order.
   */
  private function children(\DOMElement $context, string $type): array {
    $elements = [];
    foreach (self::elements($this->xpath, './/*[@data-azb="' . $type . '"]', $context) as $element) {
      $this->consume($element);
      $elements[] = $element;
    }
    return $elements;
  }

  /**
   * Returns the single element of a type inside a context.
   */
  private function only(\DOMElement $context, string $type): \DOMElement {
    $elements = $this->children($context, $type);
    if (count($elements) !== 1) {
      throw new DxprMigrationException(sprintf('One %s expected, %d found.', $type, count($elements)));
    }
    return $elements[0];
  }

  /**
   * Returns the first element of a type in a context, only that one consumed.
   */
  private function first(\DOMElement $context, string $type): \DOMElement {
    $element = self::firstElement($this->xpath, './/*[@data-azb="' . $type . '"]', $context);
    if (!$element instanceof \DOMElement) {
      throw new DxprMigrationException("No $type found.");
    }
    $this->consume($element);
    return $element;
  }

  /**
   * Returns the text of the first heading of an element.
   */
  private function headingText(\DOMElement $element, string $tag = 'h1|h2'): string {
    $query = implode(' | ', array_map(static fn(string $t): string => './/' . $t, explode('|', $tag)));
    $heading = self::firstElement($this->xpath, $query, $element);
    $text = $heading !== NULL ? trim(preg_replace('/\s+/u', ' ', $heading->textContent)) : '';
    if ($text === '') {
      throw new DxprMigrationException("No $tag heading found in {$element->getAttribute('id')}.");
    }
    return $text;
  }

  /**
   * Returns the paragraphs of an element as plain <p> tags, without styling.
   */
  private function paragraphsAsPlainHtml(\DOMElement $element): string {
    $html = '';
    foreach (self::elements($this->xpath, './/p', $element) as $paragraph) {
      $text = trim(preg_replace('/\s+/u', ' ', $paragraph->textContent));
      if ($text !== '') {
        $html .= '<p>' . Html::escape($text) . '</p>';
      }
    }
    return $html;
  }

  /**
   * Returns the inner HTML of a text block, keeping its DXPR spacing.
   *
   * @param \DOMElement $element
   *   The az_text element.
   * @param string[] $extra
   *   More CSS declarations, from the enclosing section.
   */
  private function textHtml(\DOMElement $element, array $extra = []): string {
    $spacing = array_merge($this->spacing($element), $extra);
    $html = $this->innerHtml($element);
    return $spacing === [] ? $html : '<div style="' . implode(';', $spacing) . '">' . $html . '</div>';
  }

  /**
   * Returns the margin and padding declarations of a DXPR element.
   *
   * @return string[]
   *   CSS declarations, zero values left out.
   */
  private function spacing(\DOMElement $element, string $only = '(?:margin|padding)(?:-(?:top|bottom))?'): array {
    $declarations = [];
    foreach (explode(';', $element->getAttribute('style')) as $declaration) {
      if (preg_match('/^\s*(' . $only . ')\s*:\s*(-?[0-9.]+(?:px|%)?)\s*$/', $declaration, $matches) && (float) $matches[2] !== 0.0) {
        $declarations[] = $matches[1] . ':' . $matches[2];
      }
    }
    return $declarations;
  }

  /**
   * Returns the inner HTML of an element, cleaned.
   */
  private function innerHtml(\DOMElement $element): string {
    $html = '';
    foreach ($element->childNodes as $child) {
      $html .= $this->dom->saveHTML($child);
    }
    return $this->cleanHtml($html);
  }

  /**
   * Returns the inner HTML of an element without its first heading.
   */
  private function innerHtmlWithoutFirstHeading(\DOMElement $element, string $tag): string {
    $clone = $element->cloneNode(TRUE);
    $heading = self::firstElement($this->xpath, './/' . $tag, $clone);
    $heading?->parentNode?->removeChild($heading);
    $html = '';
    foreach ($clone->childNodes as $child) {
      $html .= $this->dom->saveHTML($child);
    }
    return $this->cleanHtml($html);
  }

  /**
   * Removes DXPR markup and Outlook safelinks from migrated HTML.
   */
  private function cleanHtml(string $html): string {
    $dom = Html::load($html);
    $xpath = new \DOMXPath($dom);
    foreach (self::elements($xpath, '//*') as $element) {
      foreach (iterator_to_array($element->attributes) as $attribute) {
        if (str_starts_with($attribute->name, 'data-az')) {
          $element->removeAttribute($attribute->name);
        }
      }
    }
    foreach (self::elements($xpath, '//a[@href]') as $link) {
      $link->setAttribute('href', $this->unwrapSafelink($link->getAttribute('href')));
    }
    foreach (self::elements($xpath, '//img[@width or @height]') as $image) {
      $this->sizeAttributesToStyle($image);
    }
    return trim(Html::serialize($dom));
  }

  /**
   * Moves width/height to the style so full_html does not link the image.
   *
   * Relies on filter_image_link_to_source running before filter_image_resize.
   */
  private function sizeAttributesToStyle(\DOMElement $image): void {
    $style = trim($image->getAttribute('style'));
    $declarations = $style === '' ? [] : [rtrim($style, ';')];
    $width = trim($image->getAttribute('width'));
    $image->removeAttribute('width');
    $image->removeAttribute('height');
    if ($width !== '' && !self::styleHas($style, 'width')) {
      if (preg_match('/^\d+(\.\d+)?(px|%)?$/', $width) !== 1) {
        throw new DxprMigrationException("Unexpected width \"$width\" on image {$image->getAttribute('src')}.");
      }
      $declarations[] = 'width:' . (is_numeric($width) ? $width . 'px' : $width);
    }
    // A fixed height would distort the image once max-width shrinks it.
    if (!self::styleHas($style, 'height')) {
      $declarations[] = 'height:auto';
    }
    $image->setAttribute('style', implode(';', $declarations));
  }

  /**
   * Tells whether an inline style sets a property.
   */
  private static function styleHas(string $style, string $property): bool {
    return preg_match('/(^|;)\s*' . $property . '\s*:/i', $style) === 1;
  }

  /**
   * Returns the real URL of an Outlook safelink, or the URL as is.
   */
  private function unwrapSafelink(string $url): string {
    if (!str_contains($url, 'safelinks.protection.outlook.com')) {
      return $url;
    }
    $query = parse_url($url, PHP_URL_QUERY);
    parse_str(is_string($query) ? $query : '', $params);
    if (!isset($params['url']) || !is_string($params['url'])) {
      throw new DxprMigrationException("Outlook safelink without url parameter: $url");
    }
    return $params['url'];
  }

  /**
   * Returns a link field uri for a DXPR link.
   */
  private function linkUri(string $link): string {
    $link = $this->unwrapSafelink(trim($link));
    if ($link === '') {
      throw new DxprMigrationException('Empty link.');
    }
    return str_starts_with($link, '/') ? 'internal:' . $link : $link;
  }

  /**
   * Returns the image spec of an az_image element.
   *
   * @return array{uri: string, alt: string}
   *   The file uri and the alt text.
   */
  private function imageFromElement(\DOMElement $element, string $fallback_alt): array {
    $img = self::firstElement($this->xpath, './/img', $element);
    if (!$img instanceof \DOMElement) {
      throw new DxprMigrationException("az_image {$element->getAttribute('id')} has no img.");
    }
    return $this->imageFromUrl($img->getAttribute('src'), trim($img->getAttribute('alt')) ?: $fallback_alt);
  }

  /**
   * Returns the image spec of a DXPR image URL, by path (the fid is wrong).
   *
   * @return array{uri: string, alt: string}
   *   The file uri and the alt text.
   */
  private function imageFromUrl(string $url, string $alt): array {
    $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
    if (!preg_match('#^/sites/default/files/(.+)$#', $path, $matches)) {
      throw new DxprMigrationException("Image outside the public files: $url");
    }
    $relative = preg_replace('#^styles/[^/]+/public/#', '', $matches[1], 1, $is_derivative);
    if ($is_derivative && preg_match('/\.(png|jpe?g|gif)\.webp$/i', $relative)) {
      $relative = substr($relative, 0, -5);
    }
    return ['uri' => 'public://' . $relative, 'alt' => $alt];
  }

  /**
   * Returns the canonical watch URL of a YouTube embed URL.
   */
  private function youtubeUrl(string $url): string {
    if (!preg_match('#youtube(?:-nocookie)?\.com/(?:embed/|watch\?v=)([\w-]{11})|youtu\.be/([\w-]{11})#', $url, $matches)) {
      throw new DxprMigrationException("Not a YouTube URL: $url");
    }
    return 'https://www.youtube.com/watch?v=' . ($matches[1] ?: $matches[2]);
  }

  /**
   * Returns a readable label for a link, used as alt text when there is none.
   */
  private function hostLabel(string $uri): string {
    $host = parse_url($uri, PHP_URL_HOST);
    return is_string($host) ? preg_replace('/^www\./', '', $host) : $uri;
  }

  /**
   * Returns the elements matching an XPath query.
   *
   * @return \DOMElement[]
   *   The matching elements, in document order.
   */
  private static function elements(\DOMXPath $xpath, string $query, ?\DOMNode $context = NULL): array {
    $nodes = $xpath->query($query, $context);
    if ($nodes === FALSE) {
      throw new DxprMigrationException("Invalid XPath query: $query");
    }
    $elements = [];
    foreach ($nodes as $node) {
      if ($node instanceof \DOMElement) {
        $elements[] = $node;
      }
    }
    return $elements;
  }

  /**
   * Returns the first element matching an XPath query, NULL when none.
   */
  private static function firstElement(\DOMXPath $xpath, string $query, ?\DOMNode $context = NULL): ?\DOMElement {
    $elements = self::elements($xpath, $query, $context);
    return $elements === [] ? NULL : $elements[0];
  }

}
