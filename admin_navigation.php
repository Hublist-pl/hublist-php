<?php
declare(strict_types=1);

function admin_navigation_views(): array
{
    return [
        'pending' => ['submissions' => 'Zgłoszenia hubów', 'pings' => 'Szybkie pomiary'],
        'hubs' => ['add' => 'Dodaj hub', 'list' => 'Huby'],
        'polish_hubs' => ['list' => 'Polskie huby'],
        'downloads' => ['add' => 'Dodaj program', 'list' => 'Programy', 'categories' => 'Kategorie', 'requests' => 'Zgłoszenia', 'demo' => 'Pobrania demo'],
        'articles' => ['add' => 'Dodaj artykuł', 'list' => 'Artykuły', 'pages' => 'Strony informacyjne', 'categories' => 'Kategorie'],
        'menu' => ['items' => 'Pozycje menu', 'add' => 'Dodaj pozycję', 'icons' => 'Obrazki zakładek'],
        'members' => ['accounts' => 'Konta', 'reviews' => 'Opinie hubów'],
        'visitors' => ['traffic' => 'Ruch na stronie', 'active' => 'Aktywni odwiedzający', 'blocked' => 'Blokady IP', 'history' => 'Historia'],
        'profile' => ['profile' => 'Profil', 'contacts' => 'Odnośniki'],
        'logs' => ['errors' => 'Dziennik błędów'],
    ];
}

function admin_navigation_view(array $views, string $tab, $requested): string
{
    return is_string($requested) && isset($views[$tab][$requested]) ? $requested : '';
}

function admin_view_shows(string $current, string $view): bool
{
    return $current === '' || $current === $view;
}

function admin_navigation_return_url(string $url, string $tab, string $view): string
{
    if ($view !== '' && preg_match('/^admin\.php\?tab=' . preg_quote($tab, '/') . '(?:&|$)/', $url)) {
        return $url . '&admin_view=' . rawurlencode($view);
    }
    return $url;
}
