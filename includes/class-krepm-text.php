<?php
/**
 * Pure helpers (no WordPress or WooCommerce calls), unit-tested in test/products.test.ts.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KREPM_Text
{
    /** The most gallery photos one product keeps. */
    const MAX_GALLERY = 50;

    /**
     * A price as typed by the shop owner → the plain decimal WooCommerce stores ("1234.5").
     * Spaces, the store's thousand separator and its decimal separator are understood.
     *
     * @param mixed $raw
     * @param string $decimal_sep  The store's decimal separator (WooCommerce › Settings).
     * @param string $thousand_sep The store's thousand separator.
     * @return string|null '' when left empty, null when it isn't a price.
     */
    public static function parse_price($raw, $decimal_sep = '.', $thousand_sep = ',')
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $text = preg_replace('/\s+/u', '', (string) $raw);
        if ('' === $text) {
            return '';
        }
        $decimal_sep = '' === (string) $decimal_sep ? '.' : (string) $decimal_sep;
        $thousand_sep = (string) $thousand_sep;
        if ('' !== $thousand_sep && $thousand_sep !== $decimal_sep) {
            $text = str_replace($thousand_sep, '', $text);
        }
        if ('.' !== $decimal_sep) {
            $text = str_replace($decimal_sep, '.', $text);
        }
        if (!preg_match('/^(\d*)(?:\.(\d+))?$/', $text, $m) || ('' === $m[1] && !isset($m[2]))) {
            return null;
        }
        $whole = ltrim($m[1], '0');
        $whole = '' === $whole ? '0' : $whole;
        $fraction = isset($m[2]) ? rtrim($m[2], '0') : '';
        return '' === $fraction ? $whole : $whole . '.' . $fraction;
    }

    /**
     * What's wrong with a regular/sale price pair, as parsed by parse_price().
     *
     * @param string $regular
     * @param string $sale
     * @return string '' when fine; 'sale_without_regular' or 'sale_not_lower'.
     */
    public static function price_error($regular, $sale)
    {
        if ('' === $sale) {
            return '';
        }
        if ('' === $regular) {
            return 'sale_without_regular';
        }
        return (float) $sale < (float) $regular ? '' : 'sale_not_lower';
    }

    /**
     * Photo IDs from the form ("12,7,9" or an array) → positive whole numbers, first copy of each,
     * in order, at most MAX_GALLERY.
     *
     * @param mixed $raw
     * @return int[]
     */
    public static function image_ids($raw)
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $value) {
            if (!is_scalar($value) || !preg_match('/^\s*\d+\s*$/', (string) $value)) {
                continue;
            }
            $id = (int) $value;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
            if (count($ids) >= self::MAX_GALLERY) {
                break;
            }
        }
        return $ids;
    }

    /**
     * A list typed in one field → its items, trimmed, first copy of each, in order. Items are
     * separated by commas, or by "|" when the text has one (WooCommerce's own separator, for values
     * that contain commas). At most 100 items of 200 characters.
     *
     * @param mixed $text
     * @param bool $allow_pipe False for lists where "|" is an ordinary character (tags).
     * @return string[]
     */
    public static function split_list($text, $allow_pipe = true)
    {
        if (!is_scalar($text)) {
            return [];
        }
        $text = (string) $text;
        $parts = $allow_pipe && false !== strpos($text, '|') ? explode('|', $text) : explode(',', $text);
        $out = [];
        foreach ($parts as $part) {
            $part = trim(preg_replace('/\s+/u', ' ', $part));
            if ('' === $part || in_array($part, $out, true)) {
                continue;
            }
            $out[] = function_exists('mb_substr') ? mb_substr($part, 0, 200) : substr($part, 0, 200);
            if (count($out) >= 100) {
                break;
            }
        }
        return $out;
    }

    /**
     * The opposite of split_list(): "Red, Blue", or "A, b | C" when an item has a comma.
     *
     * @param string[] $items
     * @return string
     */
    public static function join_list(array $items)
    {
        foreach ($items as $item) {
            if (false !== strpos((string) $item, ',')) {
                return implode(' | ', $items);
            }
        }
        return implode(', ', $items);
    }

    /**
     * "A", "A and B", "A, B and C".
     *
     * @param string[] $items
     * @param string $and The word for "and" (translated by the caller).
     * @return string
     */
    public static function and_list(array $items, $and = 'and')
    {
        $items = array_values(array_map('strval', $items));
        if (count($items) < 2) {
            return isset($items[0]) ? $items[0] : '';
        }
        $last = array_pop($items);
        return implode(', ', $items) . ' ' . $and . ' ' . $last;
    }

    /**
     * The one-click next step for an order: paid and waiting → completed; waiting for payment →
     * processing (paid). '' when there is none.
     *
     * @param string $status An order status without "wc-".
     * @return string
     */
    public static function next_order_status($status)
    {
        if ('processing' === $status) {
            return 'completed';
        }
        if ('on-hold' === $status || 'pending' === $status) {
            return 'processing';
        }
        return '';
    }

    /**
     * How much a sale price takes off, in whole percent (prices parsed by parse_price()).
     *
     * @param string $regular
     * @param string $sale
     * @return int 0 when there is no valid sale.
     */
    public static function percent_off($regular, $sale)
    {
        if ('' === (string) $regular || '' === (string) $sale || '' !== self::price_error((string) $regular, (string) $sale) || (float) $regular <= 0) {
            return 0;
        }
        return (int) round((1 - (float) $sale / (float) $regular) * 100);
    }

    /**
     * A stock quantity as typed → a whole number as text (negative allowed: backorders).
     *
     * @param mixed $raw
     * @return string|null '' when left empty, null when it isn't a whole number.
     */
    public static function parse_stock($raw)
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $text = preg_replace('/\s+/u', '', (string) $raw);
        if ('' === $text) {
            return '';
        }
        if (!preg_match('/^(-?)(\d+)$/', $text, $m)) {
            return null;
        }
        $digits = ltrim($m[2], '0');
        return '' === $digits ? '0' : $m[1] . $digits;
    }

    /**
     * What's wrong with a pair of sale dates ('Y-m-d', or '' for none).
     *
     * @param mixed $from
     * @param mixed $to
     * @return string '' when fine, 'sale_dates_invalid' or 'sale_dates_order'.
     */
    public static function sale_dates_error($from, $to)
    {
        foreach ([$from, $to] as $date) {
            if (!is_string($date)) {
                return 'sale_dates_invalid';
            }
            if ('' === $date) {
                continue;
            }
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return 'sale_dates_invalid';
            }
        }
        if ('' !== $from && '' !== $to && strcmp($to, $from) < 0) {
            return 'sale_dates_order';
        }
        return '';
    }

    /** Most meta values read per product; longer text values are cut. */
    const META_MAX_KEYS = 50;
    const META_MAX_LENGTH = 1000;

    /**
     * A product's own meta as other tools may read it: public keys only (WordPress treats keys
     * starting with "_" as private), plain values only (text, numbers, true/false), the first
     * META_MAX_KEYS keys, text cut to META_MAX_LENGTH characters. The first value of a key wins.
     *
     * @param array<int,array{0: mixed, 1: mixed}> $pairs [key, value] pairs, as stored.
     * @return array<string,string|int|float|bool>
     */
    public static function public_meta(array $pairs)
    {
        $out = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || count($pair) < 2) {
                continue;
            }
            list($key, $value) = array_values($pair);
            if (!self::is_public_meta_key($key) || array_key_exists($key, $out) || !is_scalar($value)) {
                continue;
            }
            if (count($out) >= self::META_MAX_KEYS) {
                break;
            }
            if (is_string($value)) {
                $value = function_exists('mb_substr') ? mb_substr($value, 0, self::META_MAX_LENGTH) : substr($value, 0, self::META_MAX_LENGTH);
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /**
     * Meta other tools may write: the same rules as public_meta() (public keys, plain values).
     * Anything else is dropped, so private WooCommerce fields (_price, _stock…) are only ever
     * changed through WooCommerce's own setters.
     *
     * @param array<mixed,mixed> $meta key → value
     * @return array<string,string|int|float|bool>
     */
    public static function writable_meta(array $meta)
    {
        $pairs = [];
        foreach ($meta as $key => $value) {
            $pairs[] = [(string) $key, $value];
        }
        return self::public_meta($pairs);
    }

    /** Products per page of krepm_get_products(): the default and the most. */
    const PER_PAGE = 50;
    const MAX_PER_PAGE = 100;

    /** krepm_get_products() filters: the catalog visibilities, stock statuses and sorts. */
    const VISIBILITIES = ['visible', 'catalog', 'search', 'hidden'];
    const STOCK_STATUSES = ['instock', 'outofstock', 'onbackorder'];
    const SORTS = ['id', 'date', 'modified', 'name', 'menu_order', 'price', 'popularity'];
    /** Sorts that list the newest or best first unless 'order' says otherwise. */
    const SORTS_DESC = ['date', 'modified', 'popularity'];

    /**
     * krepm_get_products() arguments → clean filters. A filter left out (or null) doesn't filter;
     * a filter given with nothing usable in it (an empty list, only unknown values) sets 'none',
     * so the caller returns no products instead of all of them. Unknown keys and bad values are
     * listed in 'problems' (and set 'none'), except a bad sort, which falls back to the default.
     *
     * @param array<mixed,mixed> $args
     * @param string[] $statuses The statuses that may be listed (KREPM_Products::LISTED_STATUSES).
     * @param string[] $types The store's product types (simple, variable…).
     * @return array{filters: array<string,mixed>, none: bool, problems: string[]}
     */
    public static function product_filters(array $args, array $statuses, array $types)
    {
        $problems = [];
        $none = false;
        $f = [
            'page' => 1,
            'per_page' => self::PER_PAGE,
            'status' => array_values($statuses),
            'type' => array_values($types),
            'category' => null,
            'tag' => null,
            'attributes' => null,
            'stock' => null,
            'visibility' => null,
            'on_sale' => null,
            'featured' => null,
            'min_price' => null,
            'max_price' => null,
            'search' => '',
            'sku' => '',
            'ids' => null,
            'exclude' => [],
            'modified_after' => null,
            'orderby' => 'id',
            'order' => 'ASC',
        ];
        $order = null;
        foreach ($args as $key => $value) {
            if (null === $value) {
                continue;
            }
            switch ((string) $key) {
                case 'page':
                    $f['page'] = is_numeric($value) ? max(1, (int) $value) : 1;
                    break;
                case 'per_page':
                    $f['per_page'] = is_numeric($value) ? min(self::MAX_PER_PAGE, max(1, (int) $value)) : self::PER_PAGE;
                    break;
                case 'status':
                case 'type':
                case 'stock':
                case 'visibility':
                    $allowed = 'status' === $key ? $statuses : ('type' === $key ? $types : ('stock' === $key ? self::STOCK_STATUSES : self::VISIBILITIES));
                    $given = self::words($value);
                    $kept = array_values(array_intersect($given, $allowed));
                    foreach (array_diff($given, $allowed) as $bad) {
                        $problems[] = $key . ': unknown value "' . $bad . '"';
                    }
                    if (!$kept) {
                        $none = true;
                    }
                    $f[$key] = $kept;
                    break;
                case 'category':
                case 'tag':
                    $f[$key] = self::term_values($value);
                    if (!$f[$key]['ids'] && !$f[$key]['slugs']) {
                        $none = true;
                    }
                    break;
                case 'attributes':
                    $f['attributes'] = [];
                    if (!is_array($value) || !$value) {
                        $problems[] = 'attributes: give a list like [\'pa_color\' => [\'red\', \'blue\']]';
                        $none = true;
                        break;
                    }
                    foreach ($value as $taxonomy => $terms) {
                        $taxonomy = is_string($taxonomy) ? strtolower(trim($taxonomy)) : '';
                        if (!preg_match('/^pa_[a-z0-9_\-]+$/', $taxonomy)) {
                            $problems[] = 'attributes: "' . $taxonomy . '" is not a global attribute (pa_…)';
                            $none = true;
                            continue;
                        }
                        $values = self::term_values($terms);
                        if (!$values['ids'] && !$values['slugs']) {
                            $none = true;
                        }
                        $f['attributes'][$taxonomy] = $values;
                    }
                    break;
                case 'on_sale':
                case 'featured':
                    $flag = self::flag($value);
                    if (null === $flag) {
                        $problems[] = $key . ': use true or false';
                        $none = true;
                    }
                    $f[$key] = $flag;
                    break;
                case 'min_price':
                case 'max_price':
                    $price = self::parse_price($value, '.', '');
                    if (null === $price) {
                        $problems[] = $key . ': use a number, like 19.99';
                        $none = true;
                    }
                    $f[$key] = '' === $price ? null : $price;
                    break;
                case 'search':
                case 'sku':
                    if (!is_scalar($value)) {
                        $problems[] = $key . ': use text';
                        $none = true;
                        break;
                    }
                    $f[$key] = trim(preg_replace('/\s+/u', ' ', (string) $value));
                    break;
                case 'ids':
                    $f['ids'] = self::ids($value);
                    if (!$f['ids']) {
                        $none = true;
                    }
                    break;
                case 'exclude':
                    $f['exclude'] = self::ids($value);
                    break;
                case 'modified_after':
                    $time = self::timestamp($value);
                    if (null === $time) {
                        $problems[] = 'modified_after: use a timestamp or a date';
                        $none = true;
                    }
                    $f['modified_after'] = $time;
                    break;
                case 'orderby':
                    $sort = is_string($value) ? strtolower(trim($value)) : '';
                    if (in_array($sort, self::SORTS, true)) {
                        $f['orderby'] = $sort;
                    } else {
                        $problems[] = 'orderby: unknown sort "' . (is_scalar($value) ? (string) $value : '') . '"';
                    }
                    break;
                case 'order':
                    $dir = is_string($value) ? strtoupper(trim($value)) : '';
                    if ('ASC' === $dir || 'DESC' === $dir) {
                        $order = $dir;
                    } else {
                        $problems[] = 'order: use asc or desc';
                    }
                    break;
                default:
                    $problems[] = 'unknown filter "' . $key . '"';
                    $none = true;
            }
        }
        $f['order'] = null !== $order ? $order : (in_array($f['orderby'], self::SORTS_DESC, true) ? 'DESC' : 'ASC');
        if (null !== $f['ids']) {
            $f['ids'] = array_values(array_diff($f['ids'], $f['exclude']));
            if (!$f['ids']) {
                $none = true;
            }
        }
        if (null !== $f['min_price'] && null !== $f['max_price'] && (float) $f['min_price'] > (float) $f['max_price']) {
            $none = true;
        }
        return ['filters' => $f, 'none' => $none, 'problems' => $problems];
    }

    /**
     * One value or a list ("a,b" or ['a', 'b']) → lower-case words, first copy of each.
     *
     * @param mixed $value
     * @return string[]
     */
    private static function words($value)
    {
        $out = [];
        foreach (self::items($value) as $item) {
            $word = strtolower($item);
            if (!in_array($word, $out, true)) {
                $out[] = $word;
            }
        }
        return $out;
    }

    /**
     * Categories, tags or attribute values: whole numbers are IDs, anything else is a slug.
     *
     * @param mixed $value
     * @return array{ids: int[], slugs: string[]}
     */
    private static function term_values($value)
    {
        $out = ['ids' => [], 'slugs' => []];
        foreach (self::items($value) as $item) {
            if (preg_match('/^\d+$/', $item)) {
                $id = (int) $item;
                if ($id > 0 && !in_array($id, $out['ids'], true)) {
                    $out['ids'][] = $id;
                }
            } elseif (!in_array($item, $out['slugs'], true)) {
                $out['slugs'][] = $item;
            }
        }
        return $out;
    }

    /**
     * One value or a list → trimmed, non-empty text items (a text value may list items with commas).
     * At most 100.
     *
     * @param mixed $value
     * @return string[]
     */
    private static function items($value)
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        } elseif (is_int($value)) {
            $value = [$value];
        }
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (!is_string($item) && !is_int($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ('' !== $item) {
                $out[] = $item;
            }
            if (count($out) >= 100) {
                break;
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return int[] Positive whole numbers, first copy of each.
     */
    private static function ids($value)
    {
        $out = [];
        foreach (self::items($value) as $item) {
            $id = preg_match('/^\d+$/', $item) ? (int) $item : 0;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * @param mixed $value
     * @return bool|null Null when it isn't a yes or no.
     */
    private static function flag($value)
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && (0 === $value || 1 === $value)) {
            return 1 === $value;
        }
        if (is_string($value)) {
            $text = strtolower(trim($value));
            if (in_array($text, ['1', 'true', 'yes'], true)) {
                return true;
            }
            if (in_array($text, ['0', 'false', 'no'], true)) {
                return false;
            }
        }
        return null;
    }

    /**
     * A UTC timestamp, or a date PHP understands ("2026-12-01").
     *
     * @param mixed $value
     * @return int|null
     */
    private static function timestamp($value)
    {
        if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', trim($value)))) {
            return max(0, (int) $value);
        }
        if (is_string($value) && '' !== trim($value)) {
            $time = strtotime($value);
            return false === $time ? null : $time;
        }
        return null;
    }

    /**
     * @param mixed $key
     * @return bool
     */
    private static function is_public_meta_key($key)
    {
        return is_string($key) && '' !== $key && '_' !== $key[0] && strlen($key) <= 191
            && 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9_\-:.]*$/', $key);
    }
}
