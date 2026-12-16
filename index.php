<?php
session_start();
require_once __DIR__ . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->safeLoad();
$customerIsLoggedIn = !empty($_SESSION['customer_id']);
$showDashboardBackLink = $customerIsLoggedIn && (($_GET['nearby'] ?? '') === '1');
$customerIsLoggedInJson = json_encode($customerIsLoggedIn);
$categoryImages = [];
$categoryImageDirectory = __DIR__ . '/images/categories';
$categoryImageFiles = scandir($categoryImageDirectory);
if ($categoryImageFiles === false) {
    throw new RuntimeException('Could not read the category images directory.');
}
foreach ($categoryImageFiles as $categoryImageFile) {
    $extension = strtolower(pathinfo($categoryImageFile, PATHINFO_EXTENSION));
    if (!in_array($extension, ['png', 'jpg', 'jpeg', 'webp', 'avif'], true)) {
        continue;
    }

    $categoryImages[] = [
        'name' => pathinfo($categoryImageFile, PATHINFO_FILENAME),
        'image' => '/images/categories/' . rawurlencode($categoryImageFile)
    ];
}
usort($categoryImages, static function (array $first, array $second): int {
    return strnatcasecmp($first['name'], $second['name']);
});
$categoryImagesJson = json_encode(
    $categoryImages,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
if ($categoryImagesJson === false) {
    throw new RuntimeException('Could not encode the category images.');
}
$googleMapsApiKeyJson = json_encode(
    $_ENV['GOOGLE_MAPS_JS_API_KEY'] ?? $_ENV['GOOGLE_MAPS_API_KEY'] ?? '',
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Discover products from BuddyDukaan stores and shop from local businesses.">
    <title>Shop Local | BuddyDukaan</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #17211b;
            --muted: #68756c;
            --line: #e6ece7;
            --surface: #ffffff;
            --canvas: #f6f8f5;
            --green: #187a45;
            --green-dark: #116238;
            --green-soft: #e9f5ed;
            --orange: #e98135;
            --shadow: 0 8px 26px rgba(22, 50, 31, .07);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }

        * { box-sizing: border-box; }
        body { margin: 0; background: var(--canvas); color: var(--ink); min-height: 100vh; }
        button, input, select { font: inherit; }
        button, a, select { -webkit-tap-highlight-color: transparent; }
        a { color: inherit; }

        .site-header {
            position: sticky;
            top: 0;
            z-index: 5;
            background: rgba(255,255,255,.96);
            border-bottom: 1px solid var(--line);
            backdrop-filter: blur(12px);
        }
        .header-inner {
            max-width: 1240px;
            min-height: 76px;
            margin: auto;
            padding: 12px 24px;
            display: flex;
            align-items: center;
            gap: 24px;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: var(--green-dark);
            font-size: 1.25rem;
            font-weight: 800;
            text-decoration: none;
            white-space: nowrap;
        }
        .dashboard-back-link {
            width: 44px;
            height: 44px;
            display: inline-grid;
            place-items: center;
            flex: 0 0 auto;
            border: 1px solid var(--line);
            border-radius: 12px;
            color: var(--green-dark);
            background: #fff;
            text-decoration: none;
            transition: background .15s ease, border-color .15s ease;
        }
        .dashboard-back-link:hover { border-color: var(--green); background: var(--green-soft); text-decoration: none; }
        .dashboard-back-link:focus-visible { outline: 3px solid var(--green); outline-offset: 3px; }
        .dashboard-back-link svg { width: 19px; height: 19px; }
        .brand-mark {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border-radius: 12px;
            color: white;
            background: var(--green);
        }
        .location-button {
            min-width: 180px;
            max-width: 330px;
            padding: 8px 12px;
            display: flex;
            align-items: center;
            gap: 10px;
            border: 0;
            border-radius: 12px;
            color: var(--ink);
            text-align: left;
            background: transparent;
            cursor: pointer;
        }
        .location-button:hover { background: var(--canvas); }
        .location-copy { min-width: 0; }
        .location-label { display: block; color: var(--muted); font-size: .73rem; }
        .location-value {
            display: block;
            overflow: hidden;
            font-size: .88rem;
            font-weight: 700;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .header-search {
            display: flex;
            align-items: center;
            gap: 8px;
            flex: 1;
            min-width: 300px;
            max-width: 560px;
            margin-left: auto;
        }
        .header-search-field { position: relative; flex: 1; min-width: 0; }
        .header-search svg { position: absolute; top: 13px; left: 14px; color: var(--muted); }
        .header-search input {
            width: 100%;
            height: 46px;
            padding: 0 16px 0 43px;
            border: 1px solid var(--line);
            border-radius: 13px;
            outline: 0;
            background: var(--canvas);
        }
        .header-search input:focus { border-color: var(--green); box-shadow: 0 0 0 3px var(--green-soft); }
        .header-search select {
            width: 110px;
            height: 46px;
            padding: 0 10px;
            border: 1px solid var(--line);
            border-radius: 13px;
            color: var(--ink);
            background: var(--surface);
            cursor: pointer;
        }
        .header-search select:focus { outline: 0; border-color: var(--green); box-shadow: 0 0 0 3px var(--green-soft); }
        .shop-distance-filter {
            width: 130px;
            height: 40px;
            padding: 0 10px;
            border: 1px solid var(--line);
            border-radius: 11px;
            color: var(--ink);
            background: var(--surface);
            cursor: pointer;
        }
        .shop-distance-filter:focus { outline: 0; border-color: var(--green); box-shadow: 0 0 0 3px var(--green-soft); }
        .shop-distance-filter[hidden] { display: none; }
        .account-link {
            color: var(--green-dark);
            font-size: .9rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }
                .cart-link {
                    position: relative;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    width: 44px;
                    height: 44px;
                    border-radius: 12px;
                    color: var(--green-dark);
                    background: var(--green-soft);
                    text-decoration: none;
                    transition: background .15s ease, color .15s ease;
                }
                .cart-link:hover {
                    background: var(--green);
                    color: white;
                }
                .cart-count {
                    position: absolute;
                    top: -4px;
                    right: -4px;
                    min-width: 18px;
                    height: 18px;
                    padding: 0 5px;
                    border-radius: 9px;
                    background: var(--orange);
                    color: white;
                    font-size: .7rem;
                    font-weight: 700;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                }

                /* Tablet: Hide brand/logo, show location left, account & cart right */
                @media (max-width: 900px) {
                    .brand {
                        display: none;
                    }
                    .header-inner {
                        justify-content: space-between;
                        flex-wrap: wrap;
                    }
                    .location-button {
                        max-width: none;
                        flex: 1;
                        margin-left: 0;
                        justify-content: flex-start;
                    }
                    .header-search {
                        order: 5;
                        flex: 0 0 100%;
                        max-width: none;
                        min-width: 0;
                        margin-left: 0;
                    }
                }

                /* Mobile: Hide brand/logo, show location left, account & cart right */
                @media (max-width: 640px) {
                    .brand {
                        display: none;
                    }
                    .header-inner {
                        justify-content: space-between;
                        flex-wrap: wrap;
                    }
                    .location-button {
                        max-width: none;
                        flex: 1;
                        margin-left: 0;
                        justify-content: flex-start;
                        padding: 6px 8px;
                    }
                    .location-copy {
                        min-width: 0;
                    }
                    .location-label { font-size: .65rem; }
                    .location-value { font-size: .8rem; }
                    .header-search {
                        order: 5;
                        flex: 0 0 100%;
                        max-width: none;
                        margin-left: 0;
                    }
                    .header-search select { width: 110px; }
                    .account-link {
                        display: flex !important;
                        width: 44px;
                        height: 44px;
                        border-radius: 12px;
                        background: var(--green-soft);
                        color: var(--green-dark);
                        align-items: center;
                        justify-content: center;
                        text-decoration: none;
                        font-size: 0;
                        margin-left: 8px;
                    }
                    .account-link::before {
                        content: "";
                        width: 22px;
                        height: 22px;
                        background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='22' height='22' viewBox='0 0 24 24' fill='none' stroke='%23116238' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2'%3E%3C/path%3E%3Ccircle cx='12' cy='7' r='4'%3E%3C/circle%3E%3C/svg%3E") center/contain no-repeat;
                    }
                    .account-link:hover {
                        background: var(--green);
                        color: white;
                    }
                    .account-link:hover::before {
                        background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='22' height='22' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2'%3E%3C/path%3E%3Ccircle cx='12' cy='7' r='4'%3E%3C/circle%3E%3C/svg%3E") center/contain no-repeat;
                    }
                    .cart-link {
                        display: flex !important;
                        width: 44px;
                        height: 44px;
                        margin-left: 8px;
                    }
                    .cart-link svg { width: 22px; height: 22px; }
                }

                /* Laptop: Show account as icon (like mobile) */
                @media (min-width: 901px) {
                    .account-link {
                        display: flex;
                        width: 44px;
                        height: 44px;
                        border-radius: 12px;
                        background: var(--green-soft);
                        color: var(--green-dark);
                        align-items: center;
                        justify-content: center;
                        text-decoration: none;
                        font-size: 0;
                    }
                    .account-link::before {
                        content: "";
                        width: 22px;
                        height: 22px;
                        background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='22' height='22' viewBox='0 0 24 24' fill='none' stroke='%23116238' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2'%3E%3C/path%3E%3Ccircle cx='12' cy='7' r='4'%3E%3C/circle%3E%3C/svg%3E") center/contain no-repeat;
                    }
                    .account-link:hover {
                        background: var(--green);
                        color: white;
                    }
                    .account-link:hover::before {
                        background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='22' height='22' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2'%3E%3C/path%3E%3Ccircle cx='12' cy='7' r='4'%3E%3C/circle%3E%3C/svg%3E") center/contain no-repeat;
                    }
                }
        main { max-width: 1240px; margin: 0 auto; padding: 32px 24px 64px; }
        .welcome {
            position: relative;
            overflow: hidden;
            padding: 34px 38px;
            border-radius: 22px;
            color: white;
            background: linear-gradient(115deg, var(--green-dark), var(--green) 64%, var(--green-dark));
            box-shadow: var(--shadow);
        }
        .welcome::after {
            content: "";
            position: absolute;
            width: 230px;
            height: 230px;
            right: 7%;
            top: -110px;
            border: 1px solid rgba(255,255,255,.19);
            border-radius: 50%;
            box-shadow: 0 0 0 28px rgba(255,255,255,.06), 0 0 0 56px rgba(255,255,255,.04);
        }
        .welcome h1 { max-width: 640px; margin: 0 0 8px; font-size: clamp(1.7rem, 3vw, 2.45rem); letter-spacing: -.04em; }
        .welcome p { max-width: 620px; margin: 0; color: rgba(255,255,255,.84); line-height: 1.6; }
        .category-section { margin-top: 28px; }
        .results-heading {
            margin: 20px 0 14px;
            display: flex;
            align-items: center;
            justify-content: flex-start;
            gap: 16px;
        }
        .results-heading h2 { margin: 0; font-size: 1.2rem; }
        .category-grid { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 10px 12px; }
        .search-results-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 14px; }
        .search-result-card {
            min-width: 0;
            padding: 14px;
            display: flex;
            align-items: center;
            gap: 12px;
            border: 1px solid var(--line);
            border-radius: 14px;
            background: var(--surface);
            box-shadow: var(--shadow);
            text-decoration: none;
            transition: transform .15s ease, border-color .15s ease;
        }
        .search-result-card:hover { transform: translateY(-2px); border-color: #b7d5be; }
        .search-result-image {
            width: 64px;
            height: 64px;
            flex: 0 0 64px;
            display: grid;
            place-items: center;
            overflow: hidden;
            border-radius: 12px;
            color: var(--muted);
            background: var(--canvas);
            font-size: 1.5rem;
        }
        .search-result-image img { width: 100%; height: 100%; object-fit: cover; }
        .search-result-image.shop-logo-placeholder {
            color: var(--green-dark);
            background: var(--green-soft);
            font-size: 1.1rem;
            font-weight: 800;
            letter-spacing: .03em;
        }
        .search-result-copy { min-width: 0; }
        .search-result-copy h3 { margin: 0 0 4px; overflow-wrap: anywhere; font-size: .95rem; }
        .search-result-copy p { margin: 2px 0 0; color: var(--muted); font-size: .8rem; }
        .product-search-card { flex-direction: column; align-items: stretch; gap: 9px; }
        .product-search-link {
            min-width: 0;
            display: flex;
            flex: 1;
            flex-direction: column;
            gap: 9px;
            color: inherit;
            text-decoration: none;
        }
        .product-search-card .search-result-image {
            width: 100%;
            height: auto;
            aspect-ratio: 1 / 1;
            flex: 0 0 auto;
        }
        .product-search-card .search-result-copy h3 { font-size: .9rem; }
        .product-search-card .search-result-copy p { overflow-wrap: anywhere; }
        .product-search-price-note { margin: 0; color: var(--muted); font-size: .68rem; line-height: 1.35; }
        .product-price-help-link {
            padding: 0;
            border: 0;
            color: var(--green-dark);
            background: transparent;
            font: inherit;
            text-decoration: underline;
            cursor: pointer;
        }
        .product-search-add-button {
            width: 100%;
            min-height: 38px;
            border: 1px solid #b9d6c1;
            border-radius: 9px;
            color: var(--green-dark);
            background: #fff;
            font-size: .82rem;
            font-weight: 750;
            cursor: pointer;
        }
        .product-search-add-button:hover { border-color: var(--green); background: var(--green-soft); }
        .product-search-add-button:disabled { opacity: .65; cursor: wait; }
        .product-search-status { margin: 0; color: #b42318; font-size: .72rem; line-height: 1.35; }
        .product-search-status.success { color: var(--green-dark); }
        .product-search-status:empty { display: none; }
        .price-info-dialog { width: min(460px, calc(100% - 28px)); }
        .price-info-content > p, .price-info-content li { color: var(--muted); font-size: .9rem; line-height: 1.5; }
        .price-info-content ul { padding-left: 22px; }
        .price-info-content li + li { margin-top: 6px; }
        .price-info-content .primary-button { margin-top: 12px; }
        .category-card {
            min-width: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 8px 5px;
            border: 0;
            border-radius: 12px;
            background: transparent;
            transition: transform .16s ease;
            color: inherit;
            text-decoration: none;
        }
        .category-card:hover { transform: translateY(-2px); }
        .category-card:focus-visible { outline: 3px solid var(--green); outline-offset: 3px; }
        .category-image {
            width: min(100%, 108px);
            aspect-ratio: 1 / 1;
            display: grid;
            place-items: center;
            overflow: hidden;
            border-radius: 18px;
            background: #fff;
            box-shadow: 0 3px 12px rgba(22, 50, 31, .06);
        }
        .category-image img { width: 72%; height: 72%; object-fit: contain; }
        .category-image span { color: #83a48b; font-size: 2.4rem; }
        .category-name {
            min-height: 2.5em;
            margin: 0;
            padding: 8px 2px 0;
            display: -webkit-box;
            overflow: hidden;
            font-size: .82rem;
            line-height: 1.25;
            text-align: center;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
        }
        .state-panel {
            min-height: 230px;
            grid-column: 1 / -1;
            padding: 36px 20px;
            display: grid;
            place-items: center;
            border: 1px dashed #cbd8cd;
            border-radius: 16px;
            color: var(--muted);
            text-align: center;
            background: rgba(255,255,255,.65);
        }
        .state-panel strong { display: block; margin-bottom: 7px; color: var(--ink); font-size: 1.05rem; }
        .state-panel p { max-width: 520px; margin: 0; line-height: 1.55; }
        dialog {
            width: min(620px, calc(100% - 28px));
            max-height: min(90vh, 760px);
            padding: 0;
            border: 0;
            border-radius: 18px;
            box-shadow: 0 25px 80px rgba(15, 35, 22, .25);
            overflow-y: auto;
        }
        dialog::backdrop { background: rgba(12, 24, 16, .48); backdrop-filter: blur(3px); }
        .dialog-content { padding: 24px; }
        .dialog-header { display: flex; justify-content: space-between; gap: 14px; align-items: flex-start; }
        .dialog-header h2 { margin: 0 0 7px; font-size: 1.25rem; }
        .dialog-header p { margin: 0; color: var(--muted); font-size: .88rem; line-height: 1.45; }
        .icon-button { width: 34px; height: 34px; flex: 0 0 auto; border: 0; border-radius: 9px; background: var(--canvas); cursor: pointer; }
        .primary-button {
            width: 100%;
            min-height: 46px;
            margin-top: 20px;
            border: 0;
            border-radius: 11px;
            color: white;
            background: var(--green);
            font-weight: 750;
            cursor: pointer;
        }
        .primary-button:hover { background: var(--green-dark); }
        .primary-button:disabled { opacity: .7; cursor: wait; }
        .form-divider { margin: 18px 0; display: flex; align-items: center; gap: 12px; color: #8a958c; font-size: .8rem; }
        .form-divider::before, .form-divider::after { content: ""; height: 1px; flex: 1; background: var(--line); }
        .location-search-form { display: flex; gap: 8px; }
        .location-search-form input {
            flex: 1;
            min-width: 0;
            height: 46px;
            padding: 0 12px;
            border: 1px solid var(--line);
            border-radius: 10px;
            outline: 0;
        }
        .location-search-form input:focus { border-color: var(--green); box-shadow: 0 0 0 3px var(--green-soft); }
        .location-search-form button {
            padding: 0 16px;
            border: 0;
            border-radius: 10px;
            color: white;
            background: var(--green);
            font-weight: 700;
            cursor: pointer;
        }
        .location-search-form button:disabled { opacity: .7; cursor: wait; }
        .location-search-note { margin: 8px 0 0; color: var(--muted); font-size: .76rem; line-height: 1.45; }
        .location-suggestions {
            max-height: 220px;
            margin-top: 6px;
            overflow-y: auto;
            border: 1px solid var(--line);
            border-radius: 10px;
            background: white;
            box-shadow: var(--shadow);
        }
        .location-suggestions[hidden], .location-suggestion-branding[hidden] { display: none; }
        .location-suggestion {
            width: 100%;
            padding: 10px 12px;
            border: 0;
            color: var(--ink);
            text-align: left;
            background: white;
            cursor: pointer;
        }
        .location-suggestion + .location-suggestion { border-top: 1px solid var(--line); }
        .location-suggestion:hover, .location-suggestion:focus { background: var(--green-soft); outline: 0; }
        .location-suggestion-branding { display: flex; justify-content: flex-end; padding: 7px 3px 0; }
        .location-suggestion-branding img { width: 120px; height: 14px; object-fit: contain; }
        .location-preview { margin-top: 16px; }
        .location-preview[hidden], .location-map[hidden] { display: none; }
        .location-preview-label { margin: 0 0 10px; font-size: .9rem; font-weight: 700; }
        .location-map {
            width: 100%;
            height: 280px;
            border: 1px solid var(--line);
            border-radius: 12px;
            background: var(--canvas);
        }
        .location-confirm { margin-top: 14px; }
        .dialog-error { min-height: 20px; margin: 10px 0 0; color: #b42318; font-size: .82rem; line-height: 1.45; }
        .site-footer { padding: 22px 24px; border-top: 1px solid var(--line); color: var(--muted); font-size: .82rem; text-align: center; }
        .site-footer a { color: var(--green-dark); font-weight: 700; text-decoration: none; }

        @media (max-width: 900px) {
            .category-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }
            .header-inner { gap: 12px; }
            .location-button { min-width: 120px; }
        }
        @media (max-width: 640px) {
            .header-inner { min-height: 66px; padding: 10px 14px; flex-wrap: wrap; }
            .brand { font-size: 1.05rem; }
            .brand-mark { width: 34px; height: 34px; }
            .location-button { min-width: 0; margin-left: auto; padding: 6px; }
            .account-link { display: none; }
            main { padding: 18px 14px 42px; }
            .welcome { padding: 27px 22px; border-radius: 17px; }
            .welcome::after { right: -120px; }
            .category-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px 5px; }
            .category-card { padding: 6px 2px; }
            .category-image { border-radius: 15px; }
            .category-name { padding-top: 6px; font-size: .73rem; }
            .product-results-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px 6px; }
            .product-search-card { padding: 8px; gap: 7px; border-radius: 11px; }
            .product-search-link { gap: 7px; }
            .product-search-card .search-result-image { border-radius: 8px; }
            .product-search-card .search-result-copy h3 { font-size: .74rem; }
            .product-search-card .search-result-copy p { font-size: .67rem; }
            .product-search-price-note { font-size: .6rem; }
            .product-search-add-button { min-height: 34px; padding: 0 4px; font-size: .72rem; }
            .shop-distance-filter { width: 120px; }
            .results-heading { gap: 10px; }
        }
        @media (max-width: 360px) {
            .category-name { font-size: .69rem; }
            .results-heading h2 { font-size: 1.05rem; }
            .shop-distance-filter { width: 112px; padding: 0 6px; }
        }
    </style>
    <link rel="stylesheet" href="/cust/theme.css?v=4">
    <script src="/cust/theme.js?v=4" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <?php if ($showDashboardBackLink): ?>
                <a class="dashboard-back-link" href="/cust/dashboard.php" aria-label="Back to dashboard" title="Back to dashboard">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M19 12H5M12 19l-7-7 7-7"></path>
                    </svg>
                </a>
            <?php endif; ?>
                <a class="brand" href="/index.php" aria-label="BuddyDukaan home">
                <span class="brand-mark" aria-hidden="true">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10.5 12 3l9 7.5"></path><path d="M5 9v12h14V9M9 21v-7h6v7"></path></svg>
                </span>
                BuddyDukaan
            </a>
            <button type="button" class="location-button" id="locationButton" aria-haspopup="dialog" aria-controls="locationDialog">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"></path><circle cx="12" cy="10" r="2.5"></circle></svg>
                <span class="location-copy">
                    <span class="location-label">Deliver to</span>
                    <span class="location-value" id="locationValue">Choose your location</span>
                </span>
            </button>
            <div class="header-search">
                <label class="header-search-field" for="searchInput">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-4-4"></path></svg>
                    <input type="search" id="searchInput" placeholder="Search categories" aria-label="Search">
                </label>
                <select id="searchType" aria-label="Choose what to search">
                    <option value="category" selected>Category</option>
                    <option value="product">Product</option>
                    <option value="shop">Shops</option>
                </select>
            </div>
                <a class="account-link"
                   href="<?= $customerIsLoggedIn ? '/cust/dashboard.php' : '/cust/sign_in.php' ?>"
                   id="accountLink"
                   aria-label="<?= $customerIsLoggedIn ? 'My Account' : 'Sign in' ?>">
                    <?= $customerIsLoggedIn ? 'My Account' : 'Sign in' ?>
                </a>
                <a class="cart-link" href="/cust/cart.php" id="cartLink" style="display: none;" aria-label="Shopping Cart">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                                        <line x1="3" y1="6" x2="21" y2="6"></line>
                                        <path d="M16 10a4 4 0 0 1-8 0"></path>
                    </svg>
                    <span class="cart-count" id="cartCount">0</span>
                </a>
        </div>
    </header>

    <main>
        <section class="welcome" aria-labelledby="welcomeTitle">
            <h1 id="welcomeTitle">Good things from local shops.</h1>
            <p>Explore everyday categories from BuddyDukaan stores and support local businesses.</p>
        </section>

        <section class="category-section" aria-labelledby="categoryTitle">
            <div class="results-heading">
                <h2 id="categoryTitle">Shop by Category</h2>
                <select id="shopDistanceFilter" class="shop-distance-filter" aria-label="Filter shops by distance" hidden>
                    <option value="1">1 km</option>
                    <option value="2" selected>2 km</option>
                    <option value="5">5 km</option>
                    <option value="10">10 km</option>
                    <option value="20">20 km</option>
                    <option value="50">50 km</option>
                    <option value="100">100 km</option>
                </select>
            </div>
            <div id="categoryGrid" class="category-grid" aria-live="polite"></div>
        </section>

    </main>

    <footer class="site-footer">
        <a href="/dukaan.html">Learn about BuddyDukaan</a>
        <span> · </span>
        <a href="/dukaan/signup.php">List your store</a>
            <span> · </span>
            <a href="/cust/sign_in.php">Customer Sign In</a>
            <span> · </span>
            <a href="/Delivery/">Delivery Partner</a>
    </footer>

    <dialog id="locationDialog" aria-labelledby="locationDialogTitle">
        <div class="dialog-content">
            <div class="dialog-header">
                <div>
                    <h2 id="locationDialogTitle">Choose delivery location</h2>
                    <p>Google processes your search or coordinates to resolve the address and map point. Your selected point is used to find nearby stores.</p>
                </div>
                <button type="button" id="closeDialogButton" class="icon-button" aria-label="Close location dialog">✕</button>
            </div>
            <button type="button" id="useCurrentLocation" class="primary-button">Use my current location</button>
            <div class="form-divider">or search an address</div>
            <form id="locationSearchForm" autocomplete="off">
                <div class="location-search-form">
                    <input id="locationSearch" name="location" type="search" maxlength="160" placeholder="Enter an address, area or landmark" aria-label="Search for a location" required>
                    <button type="submit" id="locationSearchButton">Search</button>
                </div>
            </form>
            <div class="location-suggestions" id="locationSuggestions" role="listbox" aria-label="Address suggestions" hidden></div>
            <div class="location-suggestion-branding" id="locationSuggestionBranding" hidden>
                <img src="https://maps.gstatic.com/mapfiles/api-3/images/powered-by-google-on-white3.png" alt="Powered by Google">
            </div>
            <p class="location-search-note">Suggestions appear as you type. Select one to preview it on the map, or search the full text.</p>
            <p class="dialog-error" id="locationError" role="status" aria-live="polite"></p>
            <div class="location-preview" id="locationPreview" hidden>
                <p class="location-preview-label" id="locationPreviewLabel"></p>
                <button type="button" id="useSelectedLocation" class="primary-button location-confirm" disabled>Use this location</button>
                <div class="location-map" id="locationMap" role="application" aria-label="Map showing the selected location"></div>
            </div>
        </div>
    </dialog>

    <dialog id="priceInfoDialog" class="price-info-dialog" aria-labelledby="priceInfoDialogTitle">
        <div class="dialog-content price-info-content">
            <div class="dialog-header">
                <div>
                    <h2 id="priceInfoDialogTitle">How will we choose the price?</h2>
                    <p>Temporary price-selection assumption</p>
                </div>
                <button type="button" class="icon-button price-info-close-icon" aria-label="Close price information">×</button>
            </div>
            <p>At checkout, we plan to compare current offers for the same product, type and unit.</p>
            <ul>
                <li>Only offers from online shops with available stock are considered.</li>
                <li>We assume the lowest current price is the best price.</li>
                <li>If prices match, we may prefer better stock availability and then a nearer shop.</li>
            </ul>
            <p>These are temporary assumptions. Prices and stock can change, and the final selection rules will be confirmed before checkout.</p>
            <form method="dialog">
                <button type="submit" class="primary-button">Got it</button>
            </form>
        </div>
    </dialog>

    <script src="/cust/pending-cart.js"></script>
    <script>
        const GOOGLE_MAPS_API_KEY = <?php echo $googleMapsApiKeyJson; ?>;
        const customerIsLoggedIn = <?php echo $customerIsLoggedInJson; ?>;
        const categoryGrid = document.getElementById('categoryGrid');
        const searchInput = document.getElementById('searchInput');
        const searchTypeSelect = document.getElementById('searchType');
        const shopDistanceFilter = document.getElementById('shopDistanceFilter');
        const priceInfoDialog = document.getElementById('priceInfoDialog');
        priceInfoDialog.querySelector('.price-info-close-icon').addEventListener('click', () => {
            priceInfoDialog.close();
        });
        const categoryTitle = document.getElementById('categoryTitle');
        const locationButton = document.getElementById('locationButton');
        const locationDialog = document.getElementById('locationDialog');
        const locationValue = document.getElementById('locationValue');
        const locationError = document.getElementById('locationError');
        const useCurrentLocationButton = document.getElementById('useCurrentLocation');
        const locationSearchForm = document.getElementById('locationSearchForm');
        const locationSearch = document.getElementById('locationSearch');
        const locationSearchButton = document.getElementById('locationSearchButton');
        const locationSuggestions = document.getElementById('locationSuggestions');
        const locationSuggestionBranding = document.getElementById('locationSuggestionBranding');
        const locationPreview = document.getElementById('locationPreview');
        const locationPreviewLabel = document.getElementById('locationPreviewLabel');
        const locationMap = document.getElementById('locationMap');
        const useSelectedLocationButton = document.getElementById('useSelectedLocation');
        const locationCacheKey = 'buddydukaan-shop-location';
        const locationCacheTtl = 30 * 60 * 1000;
        const locationPageParams = new URLSearchParams(window.location.search);
        const categories = <?php echo $categoryImagesJson; ?>;
        let selectedLocation = null;
        let defaultCustomerAddress = null;
        let defaultCustomerAddressLabel = '';
        let locationSelectionVersion = 0;
        let pendingLocation = null;
        let locationMapInstance = null;
        let locationMarker = null;
        let placesLibraryPromise = null;
        let autocompleteSessionToken = null;
        let suggestionTimer = null;
        let suggestionRequestId = 0;
        let googleMapsLoader = null;
        let searchTimer = null;
        let searchRequestId = 0;

        function showCategoryMessage(message) {
            const panel = document.createElement('div');
            panel.className = 'state-panel';
            const copy = document.createElement('p');
            copy.textContent = message;
            panel.appendChild(copy);
            categoryGrid.replaceChildren(panel);
        }

        function createCategoryCard(category) {
            const card = document.createElement('a');
            card.className = 'category-card';
            card.href = '/category.php?category=' + encodeURIComponent(category.name);

            const imageFrame = document.createElement('div');
            imageFrame.className = 'category-image';
            const image = document.createElement('img');
            image.src = category.image;
            image.alt = category.name;
            image.loading = 'lazy';
            image.onerror = () => {
                image.remove();
                const fallback = document.createElement('span');
                fallback.setAttribute('aria-hidden', 'true');
                fallback.textContent = '▧';
                imageFrame.appendChild(fallback);
            };
            imageFrame.appendChild(image);

            const name = document.createElement('h3');
            name.className = 'category-name';
            name.textContent = category.name;
            card.append(imageFrame, name);
            return card;
        }

        function renderCategories() {
            categoryGrid.className = 'category-grid';
            categoryTitle.textContent = searchInput.value.trim() ? 'Matching Categories' : 'Shop by Category';
            const query = searchInput.value.trim().toLocaleLowerCase();
            const visibleCategories = categories.filter(category =>
                String(category.name).toLocaleLowerCase().includes(query)
            );
            if (visibleCategories.length === 0) {
                showCategoryMessage(query ? 'No categories match your search.' : 'No categories are available right now.');
                return;
            }

            const fragment = document.createDocumentFragment();
            for (const category of visibleCategories) fragment.appendChild(createCategoryCard(category));
            categoryGrid.replaceChildren(fragment);
        }

        function createSearchResultCard({ title, details, extra, href, image, fallback }) {
            const card = document.createElement('a');
            card.className = 'search-result-card';
            card.href = href;

            const imageFrame = document.createElement('span');
            imageFrame.className = 'search-result-image';
            const showImageFallback = () => {
                imageFrame.textContent = fallback || '▧';
                imageFrame.setAttribute('aria-hidden', 'true');
                if (fallback) imageFrame.classList.add('shop-logo-placeholder');
            };
            if (image) {
                const img = document.createElement('img');
                img.src = image;
                img.alt = '';
                img.loading = 'lazy';
                img.onerror = showImageFallback;
                imageFrame.appendChild(img);
            } else {
                showImageFallback();
            }

            const copy = document.createElement('span');
            copy.className = 'search-result-copy';
            const heading = document.createElement('h3');
            heading.textContent = title;
            copy.appendChild(heading);
            if (details) {
                const detailsText = document.createElement('p');
                detailsText.textContent = details;
                copy.appendChild(detailsText);
            }
            if (extra) {
                const extraText = document.createElement('p');
                extraText.textContent = extra;
                copy.appendChild(extraText);
            }
            card.append(imageFrame, copy);
            return card;
        }

        function createProductSearchCard(product) {
            const image = Array.isArray(product.images) ? product.images[0] : '';
            const price = formatProductPriceRange(product);
            const resultLink = createSearchResultCard({
                title: product.name,
                details: `${product.category}${product.product_type ? ` · ${product.product_type}` : ''}${Number.isFinite(Number(product.distance_km)) ? ` · ${Number(product.distance_km).toFixed(1)} km away` : ''}`,
                extra: price,
                href: product.store_url,
                image
            });
            const card = document.createElement('article');
            card.className = 'search-result-card product-search-card';
            const link = document.createElement('a');
            link.className = 'product-search-link';
            link.href = resultLink.href;
            link.append(...Array.from(resultLink.childNodes));

            let priceNote = null;
            if (Number(product.offer_count) > 1) {
                priceNote = document.createElement('p');
                priceNote.className = 'product-search-price-note';
                const priceHelpLink = document.createElement('button');
                priceHelpLink.type = 'button';
                priceHelpLink.className = 'product-price-help-link';
                priceHelpLink.textContent = 'Best price chosen';
                priceHelpLink.addEventListener('click', () => priceInfoDialog.showModal());
                priceNote.appendChild(priceHelpLink);
            }

            const addButton = document.createElement('button');
            addButton.type = 'button';
            addButton.className = 'product-search-add-button';
            addButton.textContent = 'ADD';
            addButton.setAttribute('aria-label', `Add ${product.name} to cart`);
            const status = document.createElement('p');
            status.className = 'product-search-status';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            addButton.addEventListener('click', () => addSearchProductToCart(product, addButton, status));

            card.append(link);
            if (priceNote) card.appendChild(priceNote);
            card.append(addButton, status);
            return card;
        }

        function formatProductPriceRange(product) {
            const format = value => new Intl.NumberFormat('en-IN', {
                style: 'currency',
                currency: 'INR',
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }).format(Number(value));
            const minimum = Number(product.min_price ?? product.price);
            const maximum = Number(product.max_price ?? product.price);
            const range = minimum === maximum ? format(minimum) : `${format(minimum)} – ${format(maximum)}`;
            return `${range}${product.unit ? ` / ${product.unit}` : ''}`;
        }

        function renderProductSearchResults(products, radiusKm) {
            categoryGrid.className = 'search-results-grid product-results-grid';
            categoryTitle.textContent = Number.isFinite(Number(radiusKm))
                ? `Products within ${Number(radiusKm)} km`
                : 'Product Search Results';
            if (!products.length) {
                showCategoryMessage('No matching in-stock products were found.');
                return;
            }
            const fragment = document.createDocumentFragment();
            for (const product of products) {
                fragment.appendChild(createProductSearchCard(product));
            }
            categoryGrid.replaceChildren(fragment);
        }

        async function addSearchProductToCart(product, button, status) {
            if (button.disabled) return;
            button.disabled = true;
            button.textContent = 'Adding…';
            status.textContent = '';
            status.classList.remove('success');
            try {
                const response = await fetch('/dukaan/api/customer-catalog.php?action=add_to_cart', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ product_id: product.id, quantity: 1 })
                });
                const result = await response.json();
                if (response.status === 401) {
                    if (!window.CustomerPendingCart.begin('add_to_cart', product.id, 1)) {
                        status.textContent = 'Could not save this cart action. Please try again.';
                        button.textContent = 'ADD';
                    }
                    return;
                }
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Could not add this product to your cart.');
                }
                setCartBadgeCount(result.cart_count);
                button.textContent = 'Added';
                status.textContent = result.message || 'Added to cart';
                status.classList.add('success');
            } catch (error) {
                status.textContent = error.message || 'Could not add this product to your cart.';
                button.textContent = 'ADD';
            } finally {
                button.disabled = false;
            }
        }

        function renderShopSearchResults(shops, radiusKm) {
            categoryGrid.className = 'search-results-grid';
            categoryTitle.textContent = Number.isFinite(Number(radiusKm))
                ? `Nearby shops within ${Number(radiusKm)} km`
                : 'Shop Search Results';
            if (!shops.length) {
                showCategoryMessage('No matching shops were found.');
                return;
            }
            const fragment = document.createDocumentFragment();
            for (const shop of shops) {
                const initials = String(shop.name || '')
                    .trim()
                    .split(/\s+/)
                    .slice(0, 2)
                    .map(part => part.charAt(0))
                    .join('')
                    .toLocaleUpperCase();
                fragment.appendChild(createSearchResultCard({
                    title: shop.name,
                    details: `${shop.city || 'Local shop'} · ${Number(shop.distance_km).toFixed(1)} km away`,
                    href: shop.store_url,
                    image: shop.logo_url,
                    fallback: initials
                }));
            }
            categoryGrid.replaceChildren(fragment);
        }

        function handleSearch() {
            searchRequestId++;
            window.clearTimeout(searchTimer);
            const query = searchInput.value.trim();
            const searchType = searchTypeSelect.value;
            shopDistanceFilter.hidden = searchType !== 'shop';
            const placeholders = {
                category: 'Search categories',
                product: 'Search products',
                shop: 'Search shops'
            };
            searchInput.placeholder = placeholders[searchType] || placeholders.category;

            if (searchType === 'category') {
                renderCategories();
                return;
            }

            if (query === '') {
                performSearch(query, searchType);
                return;
            }
            searchTimer = window.setTimeout(() => performSearch(query, searchType), 250);
        }

        async function performSearch(query, searchType) {
            const requestId = ++searchRequestId;
            categoryTitle.textContent = 'Search Results';
            categoryGrid.className = 'search-results-grid';
            showCategoryMessage('Searching…');
            try {
                let response;
                if (searchType === 'shop') {
                    if (!selectedLocation) {
                        categoryTitle.textContent = 'Shop Search Results';
                        showCategoryMessage('Choose your delivery location in the header to filter shops by distance.');
                        return;
                    }
                    const params = new URLSearchParams({
                        action: 'shops',
                        search: query,
                        latitude: String(selectedLocation.latitude),
                        longitude: String(selectedLocation.longitude),
                        distance: shopDistanceFilter.value
                    });
                    response = await fetch('/dukaan/api/customer-catalog.php?' + params.toString(), {
                        headers: { 'Accept': 'application/json' }
                    });
                } else {
                    if (!selectedLocation) {
                        showCategoryMessage('Choose your delivery location in the header to see nearby products.');
                        return;
                    }
                    response = await fetch('/dukaan/api/customer-catalog.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({
                            search: query,
                            search_type: 'product',
                            latitude: selectedLocation.latitude,
                            longitude: selectedLocation.longitude,
                            limit: 48
                        })
                    });
                }
                const result = await response.json();
                if (requestId !== searchRequestId) return;
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Search is temporarily unavailable.');
                }
                if (searchType === 'shop') renderShopSearchResults(result.shops, result.radius_km);
                else renderProductSearchResults(result.products, result.radius_km);
            } catch (error) {
                if (requestId !== searchRequestId) return;
                categoryTitle.textContent = 'Search Results';
                categoryGrid.className = 'category-grid';
                showCategoryMessage(error.message || 'Search is temporarily unavailable.');
            }
        }

        function setCartBadgeCount(count) {
            const cartCount = document.getElementById('cartCount');
            if (cartCount) cartCount.textContent = String(Number(count) || 0);
        }

        function formatCoordinates(latitude, longitude) {
            return `${latitude.toFixed(4)}, ${longitude.toFixed(4)}`;
        }

        function readLocationCache() {
            try {
                const cached = JSON.parse(sessionStorage.getItem(locationCacheKey) || 'null');
                if (!cached) return null;
                const location = cached.location;
                const validLocation = location === null || (
                    Number.isFinite(location.latitude)
                    && Number.isFinite(location.longitude)
                    && typeof location.label === 'string'
                );
                if (!Number.isFinite(cached.expiresAt) || cached.expiresAt <= Date.now() || !validLocation) {
                    sessionStorage.removeItem(locationCacheKey);
                    return null;
                }
                return cached;
            } catch (error) {
                console.error('Could not read the cached shop location:', error);
                return null;
            }
        }

        function writeLocationCache(location) {
            try {
                sessionStorage.setItem(locationCacheKey, JSON.stringify({
                    location,
                    expiresAt: Date.now() + locationCacheTtl
                }));
            } catch (error) {
                console.error('Could not cache the shop location:', error);
            }
        }

        function setSelectedLocation(location, cache = true) {
            selectedLocation = location;
            locationSelectionVersion++;
            locationValue.textContent = location.label;
            locationButton.title = location.label;
            if (cache) writeLocationCache(location);
            if (searchTypeSelect.value !== 'category') handleSearch();
        }

        function returnToCategoryAfterLocationDialog() {
            if (locationPageParams.get('openLocation') !== '1') return;
            const returnTo = locationPageParams.get('returnTo');
            if (!returnTo) return;

            try {
                const destination = new URL(returnTo, window.location.origin);
                const isStorePage = /^\/[a-z0-9][a-z0-9-]{2,78}[a-z0-9]$/i.test(destination.pathname);
                const isAllowedPage = destination.pathname === '/category.php'
                    || destination.pathname === '/cust/cart.php'
                    || destination.pathname === '/dukaan/store.php'
                    || isStorePage;
                if (destination.origin !== window.location.origin || !isAllowedPage) {
                    throw new Error('The requested return address is not a supported shopping page.');
                }
                window.location.assign(destination.pathname + destination.search + destination.hash);
            } catch (error) {
                console.error('Could not return to the selected category:', error);
            }
        }

        async function resolveCurrentLocation(latitude, longitude) {
            const coordinateLabel = formatCoordinates(latitude, longitude);
            try {
                const geocoder = await loadGoogleMapsGeocoder();
                const result = await geocoder.geocode({ location: { lat: latitude, lng: longitude } });
                const label = result.results && result.results.length
                    ? result.results[0].formatted_address
                    : '';
                if (!label) throw new Error('Google could not find a readable address for this location.');
                return { label, notice: '' };
            } catch (error) {
                console.error('Could not resolve the current location address:', error);
                return {
                    label: coordinateLabel,
                    notice: error.message || 'Address lookup unavailable.'
                };
            }
        }

        function detectLocationForSession() {
            const initialSelectionVersion = locationSelectionVersion;
            if (!navigator.geolocation) {
                writeLocationCache(null);
                locationValue.textContent = 'Location unavailable';
                return;
            }

            locationValue.textContent = 'Getting your location…';
            navigator.geolocation.getCurrentPosition(async position => {
                if (locationSelectionVersion !== initialSelectionVersion) return;
                const latitude = position.coords.latitude;
                const longitude = position.coords.longitude;
                const fallbackLocation = {
                    latitude,
                    longitude,
                    label: formatCoordinates(latitude, longitude)
                };
                setSelectedLocation(fallbackLocation);
                const requestSelectionVersion = locationSelectionVersion;
                const resolved = await resolveCurrentLocation(latitude, longitude);
                if (locationSelectionVersion !== requestSelectionVersion) return;
                setSelectedLocation({ ...fallbackLocation, label: resolved.label });
            }, error => {
                if (locationSelectionVersion === initialSelectionVersion) {
                    writeLocationCache(null);
                    locationValue.textContent = 'Location unavailable';
                }
                console.warn('Could not detect the customer location:', error.message);
            }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
        }

        function restoreLocationForSession() {
            if (customerIsLoggedIn) {
                return;
            }
            const cached = readLocationCache();
            if (!cached) {
                detectLocationForSession();
                return;
            }
            if (cached.location) {
                setSelectedLocation(cached.location, false);
            } else {
                locationValue.textContent = 'Location unavailable';
            }
        }

        async function loadDefaultCustomerAddress() {
            if (!customerIsLoggedIn) return;

            try {
                const response = await fetch('/dukaan/api/customer-address.php', {
                    headers: { 'Accept': 'application/json' }
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Your saved delivery address could not be loaded.');
                }

                defaultCustomerAddress = result.location;
                defaultCustomerAddressLabel = result.address_label;
                if (defaultCustomerAddressLabel) {
                    locationValue.textContent = defaultCustomerAddressLabel;
                    locationButton.title = defaultCustomerAddressLabel;
                }

                if (defaultCustomerAddress) {
                    setSelectedLocation(defaultCustomerAddress);
                    if (locationDialog.open && !pendingLocation) renderLocationPreview(defaultCustomerAddress);
                    return;
                }
                if (defaultCustomerAddressLabel) return;

                const cached = readLocationCache();
                if (cached && cached.location) {
                    setSelectedLocation(cached.location, false);
                } else if (cached) {
                    locationValue.textContent = 'Location unavailable';
                } else {
                    detectLocationForSession();
                }
            } catch (error) {
                locationError.textContent = error.message
                    || 'Your saved delivery address could not be loaded. Choose a location to find nearby shops.';
                console.error('Could not load the customer default address:', error);
            }
        }

        function loadGoogleMapsGeocoder() {
            if (window.google && window.google.maps && window.google.maps.Geocoder) {
                return Promise.resolve(new window.google.maps.Geocoder());
            }
            if (!GOOGLE_MAPS_API_KEY) {
                return Promise.reject(new Error('Google address lookup is not configured.'));
            }
            if (!googleMapsLoader) {
                googleMapsLoader = new Promise((resolve, reject) => {
                    const callbackName = 'buddyDukaanGoogleMapsReady';
                    window[callbackName] = () => {
                        delete window[callbackName];
                        if (window.google && window.google.maps && window.google.maps.Geocoder) {
                            resolve(new window.google.maps.Geocoder());
                        } else {
                            reject(new Error('Google address lookup could not start.'));
                        }
                    };
                    const script = document.createElement('script');
                    script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(GOOGLE_MAPS_API_KEY)}&callback=${callbackName}&loading=async`;
                    script.async = true;
                    script.onerror = () => {
                        delete window[callbackName];
                        reject(new Error('Google address lookup could not be loaded.'));
                    };
                    document.head.appendChild(script);
                }).catch(error => {
                    googleMapsLoader = null;
                    throw error;
                });
            }
            return googleMapsLoader;
        }

        function loadGoogleMapsPlacesLibrary() {
            if (!placesLibraryPromise) {
                placesLibraryPromise = loadGoogleMapsGeocoder()
                    .then(() => window.google.maps.importLibrary('places'))
                    .catch(error => {
                        placesLibraryPromise = null;
                        throw error;
                    });
            }
            return placesLibraryPromise;
        }

        function hideLocationSuggestions() {
            locationSuggestions.replaceChildren();
            locationSuggestions.hidden = true;
            locationSuggestionBranding.hidden = true;
        }

        async function selectLocationSuggestion(prediction) {
            const currentRequest = ++suggestionRequestId;
            clearTimeout(suggestionTimer);
            hideLocationSuggestions();
            locationError.textContent = 'Loading the selected address…';
            useSelectedLocationButton.disabled = true;
            try {
                const place = prediction.toPlace();
                await place.fetchFields({ fields: ['location', 'formattedAddress', 'displayName'] });
                if (currentRequest !== suggestionRequestId) return;
                if (!place.location) throw new Error('Could not find a map point for that suggestion.');
                const label = place.formattedAddress
                    || (place.displayName && place.displayName.text)
                    || locationSearch.value.trim();
                locationSearch.value = label;
                autocompleteSessionToken = null;
                renderLocationPreview({
                    latitude: place.location.lat(),
                    longitude: place.location.lng(),
                    label
                });
            } catch (error) {
                if (currentRequest === suggestionRequestId) {
                    locationError.textContent = error.message || 'Could not load that address.';
                    useSelectedLocationButton.disabled = !pendingLocation;
                }
            }
        }

        async function fetchLocationSuggestions(query, currentRequest) {
            try {
                const places = await loadGoogleMapsPlacesLibrary();
                if (currentRequest !== suggestionRequestId || query !== locationSearch.value.trim()) return;
                if (!autocompleteSessionToken) {
                    autocompleteSessionToken = new places.AutocompleteSessionToken();
                }
                const response = await places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
                    input: query,
                    language: 'en-IN',
                    region: 'in',
                    sessionToken: autocompleteSessionToken
                });
                if (currentRequest !== suggestionRequestId || query !== locationSearch.value.trim()) return;

                const predictions = response.suggestions
                    .map(suggestion => suggestion.placePrediction)
                    .filter(Boolean);
                if (predictions.length === 0) {
                    hideLocationSuggestions();
                    locationError.textContent = 'No suggestions found. Try a nearby area or landmark.';
                    return;
                }

                const fragment = document.createDocumentFragment();
                for (const prediction of predictions) {
                    const option = document.createElement('button');
                    option.type = 'button';
                    option.className = 'location-suggestion';
                    option.setAttribute('role', 'option');
                    option.textContent = prediction.text.toString();
                    option.addEventListener('click', () => selectLocationSuggestion(prediction));
                    fragment.appendChild(option);
                }
                locationSuggestions.replaceChildren(fragment);
                locationSuggestions.hidden = false;
                locationSuggestionBranding.hidden = false;
                locationError.textContent = '';
            } catch (error) {
                if (currentRequest === suggestionRequestId) {
                    hideLocationSuggestions();
                    locationError.textContent = 'Live suggestions are unavailable. You can still search the full address.';
                    console.error('Could not fetch address suggestions:', error);
                }
            }
        }

        locationSearch.addEventListener('input', () => {
            locationError.textContent = '';
            clearTimeout(suggestionTimer);
            const query = locationSearch.value.trim();
            const currentRequest = ++suggestionRequestId;
            hideLocationSuggestions();
            if (pendingLocation) {
                pendingLocation = null;
                locationPreview.hidden = true;
                useSelectedLocationButton.disabled = true;
            }
            if (query.length === 0) {
                autocompleteSessionToken = null;
                return;
            }
            if (query.length < 2) return;
            suggestionTimer = setTimeout(() => {
                fetchLocationSuggestions(query, currentRequest);
            }, 250);
        });

        function renderLocationPreview(location, notice = '') {
            hideLocationSuggestions();
            pendingLocation = location;
            locationPreview.hidden = false;
            locationPreviewLabel.textContent = location.label || formatCoordinates(location.latitude, location.longitude);
            useSelectedLocationButton.disabled = false;
            locationError.textContent = notice;

            const maps = window.google && window.google.maps;
            if (!maps || !maps.Map || !maps.Marker) {
                locationMap.hidden = true;
                locationError.textContent = notice
                    ? `${notice} The map preview is unavailable; coordinates remain selectable.`
                    : 'The map preview is unavailable. You can still use this location.';
                return;
            }

            locationMap.hidden = false;
            locationError.textContent = notice ? `${notice} Showing the pin at coordinates.` : '';
            const position = { lat: location.latitude, lng: location.longitude };
            try {
                if (!locationMapInstance) {
                    locationMapInstance = new maps.Map(locationMap, {
                        center: position,
                        zoom: 16,
                        mapTypeControl: false,
                        streetViewControl: false,
                        fullscreenControl: false
                    });
                    locationMarker = new maps.Marker({
                        map: locationMapInstance,
                        position,
                        title: locationPreviewLabel.textContent
                    });
                } else {
                    locationMapInstance.setCenter(position);
                    locationMapInstance.setZoom(16);
                    locationMarker.setPosition(position);
                    locationMarker.setTitle(locationPreviewLabel.textContent);
                }
                requestAnimationFrame(() => {
                    maps.event.trigger(locationMapInstance, 'resize');
                    locationMapInstance.setCenter(position);
                });
            } catch (error) {
                locationMap.hidden = true;
                locationError.textContent = notice || 'The map preview could not be displayed.';
                console.error('Could not display the selected location on the map:', error);
            }
        }

        async function previewCurrentLocation(latitude, longitude) {
            const resolved = await resolveCurrentLocation(latitude, longitude);
            renderLocationPreview({
                latitude,
                longitude,
                label: resolved.label
            }, resolved.notice);
        }

        locationButton.addEventListener('click', () => {
            locationError.textContent = '';
            locationDialog.showModal();
            if (selectedLocation) renderLocationPreview(selectedLocation);
        });
        locationDialog.addEventListener('close', returnToCategoryAfterLocationDialog);
        document.getElementById('closeDialogButton').addEventListener('click', () => locationDialog.close());
        useCurrentLocationButton.addEventListener('click', () => {
            if (!navigator.geolocation) {
                locationError.textContent = 'Location access is not supported by this browser.';
                return;
            }

            useCurrentLocationButton.disabled = true;
            locationSearchButton.disabled = true;
            useCurrentLocationButton.textContent = 'Getting your location…';
            useSelectedLocationButton.disabled = true;
            locationError.textContent = 'Allow location access in your browser when prompted.';
            navigator.geolocation.getCurrentPosition(
                position => {
                    locationError.textContent = 'Finding the address and map point…';
                    previewCurrentLocation(position.coords.latitude, position.coords.longitude).finally(() => {
                        useCurrentLocationButton.disabled = false;
                        locationSearchButton.disabled = false;
                        useCurrentLocationButton.textContent = 'Use my current location';
                        useSelectedLocationButton.disabled = !pendingLocation;
                    });
                },
                error => {
                    useCurrentLocationButton.disabled = false;
                    locationSearchButton.disabled = false;
                    useCurrentLocationButton.textContent = 'Use my current location';
                    const messages = {
                        1: 'Permission denied. Allow location access in your browser settings, then try again.',
                        2: 'Your location is unavailable. Check your device location settings and try again.',
                        3: 'The location request timed out. Please try again.'
                    };
                    locationError.textContent = messages[error.code] || 'Could not get your location. Please try again.';
                    useSelectedLocationButton.disabled = !pendingLocation;
                },
                { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
            );
        });
        locationSearchForm.addEventListener('submit', async event => {
            event.preventDefault();
            clearTimeout(suggestionTimer);
            suggestionRequestId++;
            hideLocationSuggestions();
            autocompleteSessionToken = null;
            const query = locationSearch.value.trim();
            if (query.length < 2) {
                locationError.textContent = 'Enter at least 2 characters to search.';
                return;
            }

            locationError.textContent = 'Searching for that address…';
            locationSearchButton.disabled = true;
            useCurrentLocationButton.disabled = true;
            useSelectedLocationButton.disabled = true;
            locationSearchButton.textContent = 'Searching…';
            try {
                const geocoder = await loadGoogleMapsGeocoder();
                const result = await geocoder.geocode({ address: query, region: 'IN' });
                const place = result.results && result.results.length ? result.results[0] : null;
                const point = place && place.geometry ? place.geometry.location : null;
                if (!place || !point || !place.formatted_address) {
                    throw new Error('No matching address found. Try a nearby area or landmark.');
                }
                renderLocationPreview({
                    latitude: point.lat(),
                    longitude: point.lng(),
                    label: place.formatted_address
                });
            } catch (error) {
                locationError.textContent = error.message || 'Could not search that location. Please try again.';
            } finally {
                locationSearchButton.disabled = false;
                useCurrentLocationButton.disabled = false;
                locationSearchButton.textContent = 'Search';
                useSelectedLocationButton.disabled = !pendingLocation;
            }
        });
        useSelectedLocationButton.addEventListener('click', () => {
            if (!pendingLocation) return;
            setSelectedLocation(pendingLocation);
            locationDialog.close();
        });

        const nearbyShopsRequested = locationPageParams.get('nearby') === '1';
        if (nearbyShopsRequested) {
            searchTypeSelect.value = 'shop';
            searchInput.value = locationPageParams.get('search') || '';
            const requestedDistance = locationPageParams.get('distance');
            if (Array.from(shopDistanceFilter.options).some(option => option.value === requestedDistance)) {
                shopDistanceFilter.value = requestedDistance;
            }
        }

        searchInput.addEventListener('input', handleSearch);
        searchTypeSelect.addEventListener('change', handleSearch);
        shopDistanceFilter.addEventListener('change', handleSearch);
        renderCategories();
        restoreLocationForSession();
        loadDefaultCustomerAddress();
        if (nearbyShopsRequested && !selectedLocation) handleSearch();
        if (locationPageParams.get('openLocation') === '1') {
            locationDialog.showModal();
            if (selectedLocation) renderLocationPreview(selectedLocation);
        }

                                // Cart functionality
                                const cartLink = document.getElementById('cartLink');
                                const accountLink = document.getElementById('accountLink');

                                // Update cart count - global function
                                async function updateCartCount() {
                                    try {
                                        const response = await fetch('/dukaan/api/customer-catalog.php?action=cart_count', {
                                            headers: { 'Accept': 'application/json' }
                                        });
                                        const result = await response.json();
                                        if (!response.ok || !result.success) {
                                            throw new Error(result.message || 'Could not load cart contents.');
                                        }
                                        setCartBadgeCount(result.count);
                                    } catch (error) {
                                        console.error('Cart count update failed:', error);
                                    }
                                }

                                // Update cart UI visibility based on auth status
                                function updateCartVisibility(authenticated) {
                                    if (authenticated) {
                                        if (cartLink) cartLink.style.display = 'flex';
                                        if (accountLink) {
                                            accountLink.href = '/cust/dashboard.php';
                                        }
                                    } else {
                                        if (cartLink) cartLink.style.display = 'none';
                                        if (accountLink) {
                                            accountLink.href = '/cust/sign_in.php';
                                        }
                                    }
                                }

                                // Check if user is logged in and update UI accordingly
                                async function checkAuthAndUpdateCart() {
                                    try {
                                        const response = await fetch('/dukaan/api/customer-catalog.php?action=check_auth', {
                                            headers: { 'Accept': 'application/json' }
                                        });
                                        const result = await response.json();
                                        if (result.success) {
                                            updateCartVisibility(result.authenticated);
                                            if (result.authenticated) {
                                                await updateCartCount();
                                                await window.CustomerPendingCart.resume();
                                            }
                                        }
                                    } catch (error) {
                                        console.error('Auth check failed:', error);
                                    }
                                }

                                // Initialize cart/auth check on page load
                                checkAuthAndUpdateCart();
    </script>
</body>
</html>
