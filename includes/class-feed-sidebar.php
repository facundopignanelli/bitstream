<?php
/**
 * BitStream Feed Sidebar
 *
 * The timeline's filter controls (type links, search form, date archive, hashtags, moods).
 * The feed prints them in more than one place (desktop sidebars, mobile tabs, mobile search
 * screen); each block is rendered here once.
 *
 * @package BitStream
 */

// Exit if accessed directly
if (!defined('ABSPATH'))
    exit;

class BitStream_Feed_Sidebar
{
    /** @var array Filters from BitStream_Feed_Query::read_filters(). */
    private $filters;

    /** @var string Feed URL without any filter. */
    private $base_url;

    public function __construct(array $filters, $base_url)
    {
        $this->filters = $filters;
        $this->base_url = (string) $base_url;
    }

    /**
     * The feed URL with the current filters, changed by $changes (e.g. ['month' => '']).
     */
    public function url(array $changes = [])
    {
        $filters = array_merge($this->filters, $changes);
        $params = [];
        foreach (['type', 'month', 'search', 'hashtag', 'emotion'] as $key) {
            $value = (string) ($filters[$key] ?? '');
            if ($value === '' || ($key === 'type' && $value === 'all')) {
                continue;
            }
            // add_query_arg() does not encode values: "a&b" would split the parameter.
            $params['bitstream_' . $key] = rawurlencode($value);
        }
        return empty($params) ? $this->base_url : add_query_arg($params, $this->base_url);
    }

    /**
     * All / Bits / Rebits / Emotions links.
     */
    public function type_links()
    {
        $html = '';
        foreach (['all' => 'All', 'bits' => 'Bits', 'rebits' => 'Rebits', 'emotions' => 'Emotions'] as $type => $label) {
            $active = $this->filters['type'] === $type ? 'is-active' : '';
            $html .= '<a class="bitstream-filter-link ' . $active . '" href="' . esc_url($this->url(['type' => $type])) . '">' . esc_html($label) . '</a>';
        }
        return $html;
    }

    /**
     * Search form that keeps the type, month and mood filters.
     */
    public function search_form()
    {
        $html = '<form class="bitstream-filter-search" method="get" action="' . esc_url($this->base_url) . '">';
        if ($this->filters['type'] !== 'all') {
            $html .= '<input type="hidden" name="bitstream_type" value="' . esc_attr($this->filters['type']) . '">';
        }
        if ($this->filters['month'] !== '') {
            $html .= '<input type="hidden" name="bitstream_month" value="' . esc_attr($this->filters['month']) . '">';
        }
        if ($this->filters['emotion'] !== '') {
            $html .= '<input type="hidden" name="bitstream_emotion" value="' . esc_attr($this->filters['emotion']) . '">';
        }
        $html .= '<input type="search" name="bitstream_search" value="' . esc_attr($this->filters['search']) . '" placeholder="Search posts...">';
        $html .= '<button type="submit">Search</button>';
        $html .= '</form>';
        return $html;
    }

    /**
     * "All dates" plus one collapsible list of months per year.
     *
     * @param array  $rows      Rows with y, m, c (year, month, count).
     * @param string $open_attr Attribute for the year that starts open ('open', or
     *                          'data-default-open="1"' where the script decides).
     */
    public function archive_list(array $rows, $open_attr = 'data-default-open="1"')
    {
        $month_filter = $this->filters['month'];
        $html = '<a class="bitstream-filter-link ' . ($month_filter === '' ? 'is-active' : '') . '" href="' . esc_url($this->url(['month' => ''])) . '">All dates</a>';

        $by_year = [];
        foreach ($rows as $row) {
            $year = (int) $row->y;
            if (!isset($by_year[$year])) {
                $by_year[$year] = ['total' => 0, 'months' => []];
            }
            $by_year[$year]['total'] += (int) $row->c;
            $by_year[$year]['months'][] = ['m' => (int) $row->m, 'c' => (int) $row->c];
        }

        $selected_year = $month_filter !== '' ? substr($month_filter, 0, 4) : '';
        $index = 0;
        foreach ($by_year as $year => $year_data) {
            $is_open = ($selected_year === strval($year)) || ($selected_year === '' && $index === 0);
            $html .= '<details class="bitstream-archive-year"' . ($is_open ? ' ' . $open_attr : '') . '>';
            $html .= '<summary class="bitstream-archive-year-summary">';
            $html .= '<span class="bitstream-archive-year-label">' . esc_html(strval($year)) . '</span>';
            $html .= '<span class="bitstream-archive-year-count">(' . intval($year_data['total']) . ')</span>';
            $html .= '</summary><div class="bitstream-archive-months">';
            foreach ($year_data['months'] as $month_data) {
                $value = sprintf('%04d-%02d', $year, $month_data['m']);
                $active = $month_filter === $value ? ' is-active' : '';
                $label = date_i18n('F', mktime(0, 0, 0, $month_data['m'], 1, $year));
                $html .= '<a class="bitstream-filter-link' . $active . '" href="' . esc_url($this->url(['month' => $value])) . '">';
                $html .= '<strong class="bitstream-archive-label">' . esc_html($label) . '</strong> <span class="bitstream-archive-count">(' . intval($month_data['c']) . ')</span>';
                $html .= '</a>';
            }
            $html .= '</div></details>';
            $index++;
        }
        return $html;
    }

    /**
     * Hashtag links with their counts.
     *
     * @param array $counts tag => count
     */
    public function hashtag_links(array $counts)
    {
        $selected = mb_strtolower($this->filters['hashtag'], 'UTF-8');
        $html = '';
        foreach ($counts as $tag => $count) {
            $tag = (string) $tag;
            $active = $selected === mb_strtolower($tag, 'UTF-8') ? ' is-active' : '';
            $html .= '<a class="bitstream-filter-link bitstream-hashtag-sidebar-link' . $active . '" href="' . esc_url($this->url(['hashtag' => $tag])) . '">';
            $html .= '<span class="bitstream-hashtag-sidebar-tag">#' . esc_html($tag) . '</span>';
            $html .= '<span class="bitstream-archive-count">(' . intval($count) . ')</span>';
            $html .= '</a>';
        }
        return $html;
    }

    /**
     * Mood links with their counts.
     *
     * @param array $counts key => ['emoji', 'emotion', 'count']
     */
    public function emotion_links(array $counts)
    {
        $selected = mb_strtolower($this->filters['emotion'], 'UTF-8');
        $html = '';
        foreach ($counts as $key => $data) {
            $active = $selected === (string) $key ? ' is-active' : '';
            $html .= '<a class="bitstream-filter-link bitstream-emotion-sidebar-link' . $active . '" href="' . esc_url($this->url(['emotion' => $data['emotion']])) . '">';
            $html .= '<span class="bitstream-emotion-sidebar-tag">' . esc_html(trim($data['emoji'] . ' ' . $data['emotion'])) . '</span>';
            $html .= '<span class="bitstream-archive-count">(' . intval($data['count']) . ')</span>';
            $html .= '</a>';
        }
        return $html;
    }
}
