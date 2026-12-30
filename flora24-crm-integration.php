<?php
/**
 * Plugin Name: Flora24 CRM Integration for MFlowers
 * Description: Synchronization of prices and availability via Flora24 API with advanced error logging and quick ID editing.
 * Version: 1.6.16
 * Author: Roman NMSK
 */

if (!defined('ABSPATH')) exit;

// =========================================================================
// 1. SETTINGS & OPTIONS PAGE
// =========================================================================

add_action('admin_menu', 'mflowers_flora24_menu');
function mflowers_flora24_menu() {
    add_options_page(
        'Flora 24 Інтеграція',
        'Flora 24',
        'manage_woocommerce',
        'mflowers-flora24',
        'mflowers_flora24_page_render'
    );
}

function mflowers_flora24_page_render() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die(__('У вас немає достатньо прав для доступу до цієї сторінки.'));
    }

    // Save Settings Process
    if (isset($_POST['mflowers_flora24_save_settings']) && check_admin_referer('flora24_settings_nonce')) {
        update_option('mflowers_flora24_api_key', sanitize_text_field($_POST['flora24_api_key']));
        
        $cron_enable = isset($_POST['flora24_cron_enable']) ? 'yes' : 'no';
        update_option('mflowers_flora24_cron_enable', $cron_enable);
        update_option('mflowers_flora24_cron_interval', intval($_POST['flora24_cron_interval']));

        if (class_exists('ActionScheduler')) {
            as_unschedule_all_actions('mflowers_flora24_cron_sync_event');
            
            if ($cron_enable === 'yes') {
                as_schedule_recurring_action(time(), intval($_POST['flora24_cron_interval']), 'mflowers_flora24_cron_sync_event');
            }
        }

        echo '<div class="updated"><p>Налаштування успішно збережено!</p></div>';
    }

    $api_key       = get_option('mflowers_flora24_api_key', '');
    $cron_enable   = get_option('mflowers_flora24_cron_enable', 'no');
    $cron_interval = get_option('mflowers_flora24_cron_interval', HOUR_IN_SECONDS);

    $intervals = [
        900    => 'Кожні 15 хвилин',
        1800   => 'Кожні 30 хвилин',
        3600   => 'Кожну годину (Рекомендовано)',
        7200   => 'Кожні 2 години',
        10800  => 'Кожні 3 години',
        14400  => 'Кожні 4 години',
        21600  => 'Кожні 6 годин',
        43200  => 'Кожні 12 годин',
        86400  => 'Раз на добу',
        172800 => 'Раз на 2 дні',
    ];
    ?>
    <div class="wrap">
        <h1>Керування синхронізацією Flora 24</h1>
        
        <div class="card" style="max-width: 100%; margin-top: 20px; padding: 15px;">
            <?php if (!empty($api_key)) : ?>
                <details>
                    <summary style="font-size: 14px; font-weight: 600; cursor: pointer; color: #2271b1; user-select: none;">
                        Налаштування інтеграції та автооновлення (Натисніть, щоб розгорнути)
                    </summary>
                    <div style="margin-top: 15px; border-top: 1px solid #eee; padding-top: 10px;">
            <?php else : ?>
                <h2>Налаштування підключення</h2>
                <div>
            <?php endif; ?>

                <form method="post" action="">
                    <?php wp_nonce_field('flora24_settings_nonce'); ?>
                    <table class="form-table" style="margin-top: 0;">
                        <tr>
                            <th scope="row" style="width: 180px; padding: 10px 10px 10px 0;"><label for="flora24_api_key">X-API-Key</label></th>
                            <td>
                                <input type="password" id="flora24_api_key" name="flora24_api_key" value="<?php echo esc_attr($api_key); ?>" class="regular-text" style="width: 100%; max-width: 450px;" />
                                <button type="button" class="button" id="flora24-check-key">Перевірити ключ</button>
                                <button type="button" class="button" id="flora24-check-recipes">Перевірити залишки рецептів</button>
                                <p id="flora24-key-result" role="status" aria-live="polite"></p>
                                <p class="description">Перевірка використовує введений ключ без збереження налаштувань. Запит надсилається до api.flora24.online. Товари не змінюються.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row" style="padding: 10px 10px 10px 0;">Автооновлення</th>
                            <td>
                                <label for="flora24_cron_enable">
                                    <input type="checkbox" id="flora24_cron_enable" name="flora24_cron_enable" value="1" <?php checked($cron_enable, 'yes'); ?> />
                                    Увімкнути автоматичну синхронізацію цін та залишків у фоні
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row" style="padding: 10px 10px 10px 0;"><label for="flora24_cron_interval">Періодичність</label></th>
                            <td>
                                <select id="flora24_cron_interval" name="flora24_cron_interval" style="min-width: 200px;">
                                    <?php foreach ($intervals as $seconds => $label) : ?>
                                        <option value="<?php echo esc_attr($seconds); ?>" <?php selected($cron_interval, $seconds); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Виберіть оптимальний час між фоновими запитами до CRM</p>
                            </td>
                        </tr>
                    </table>
                    <p class="submit" style="margin: 10px 0 0 0; padding: 0;">
                        <input type="submit" name="mflowers_flora24_save_settings" class="button button-primary" value="Зберегти налаштування" />
                    </p>
                </form>

            <?php if (!empty($api_key)) : ?>
                    </div>
                </details>
            <?php else : ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($api_key)) : ?>
            <!-- Actions Block -->
            <div style="margin-top: 20px; margin-bottom: 20px;">
                <button type="button" id="mflowers-scan-products" class="button button-secondary">
                    <span class="dashicons dashicons-search" style="vertical-align: middle; margin-top:-3px;"></span> Знайти товари з Flora24 ID
                </button>
                <button type="button" id="mflowers-sync-selected" class="button button-primary" style="display:none; margin-left: 10px;">
                    Синхронізувати вибрані (<span id="selected-count">0</span>)
                </button>
                <div id="flora24-absence-options" style="display:none; margin-top:12px;">
                    <label><input type="checkbox" id="flora24-unknown-absent" autocomplete="off">
                        Встановити «Немає» для вибраних букетів із невідомою наявністю
                    </label>
                    <p class="description">Лише для цього запуску. Flora24 може не повернути залишок навіть для рецепта, який можна зібрати.</p>
                </div>
            </div>

            <style>
                .f24-layout {display:grid; gap:16px; align-items:start; margin-bottom:24px}
                .f24-layout > * {min-width:0}
                #mflowers-products-table-wrapper {overflow-x:auto; container-type:inline-size}
                .f24-layout .widefat {width:100%; min-width:615px; table-layout:fixed}
                .f24-layout .widefat :is(th,td) {vertical-align:middle; padding:6px; font-size:12px; line-height:1.4}
                .f24-layout .widefat .check-column {width:24px; text-align:center; padding:5px}
                .f24-layout .check-column input {margin:0}
                .f24-layout .widefat td {overflow-wrap:anywhere}
                .f24-layout .widefat th:nth-child(3) {width:64px}
                .f24-layout .widefat th:nth-child(4) {width:94px}
                #f24-sort-stock {display:inline-flex; align-items:center; gap:4px; padding:0; background:none; border:0; font:inherit; color:#135e96; cursor:pointer; white-space:nowrap}
                #f24-sort-stock:focus-visible {outline:2px solid #2271b1; outline-offset:2px}
                #f24-sort-stock:hover {text-decoration:underline}
                .f24-layout .widefat th:nth-child(5) {width:172px}
                .f24-layout .widefat th:last-child {width:84px; text-align:center}
                #mflowers-products-rows > tr:hover {background:#edf6ff}
                .f24-id {display:flex; align-items:center; gap:3px; min-width:0}
                .f24-id-text {font:11px/1.45 monospace; color:#646970; min-width:0; user-select:all}
                .f24-crm-link {display:inline-grid; place-items:center; flex:0 0 22px; height:22px; text-decoration:none; border-radius:3px}
                .f24-crm-link .dashicons {font-size:16px; line-height:20px}
                .f24-crm-link:hover, .f24-crm-link:focus-visible {background:#e0f0fc; color:#135e96}
                .f24-name {font-size:13px; font-weight:600}
                .f24-actions {display:flex; gap:4px; justify-content:center}
                .f24-layout .f24-actions .button {padding:0; width:35px; height:32px; display:grid; place-items:center}
                .f24-actions .dashicons {font-size:17px; line-height:20px}
                .f24-layout .widefat .mark-absent {white-space:nowrap; line-height:1.5; min-height:26px; height:auto; padding:2px 7px; font-size:12px}
                .f24-warning {display:flex; align-items:center; flex-wrap:wrap; gap:3px 10px}
                .f24-product small {color:#646970; white-space:nowrap}
                .f24-layout .prod-price {font-variant-numeric:tabular-nums}
                .f24-id-heading {display:none}
                .f24-layout .widefat thead th:not(:last-child) {text-align:left}
                @container (min-width:730px) {
                    .f24-layout .widefat th:nth-child(4) {width:13%}
                    .f24-layout .widefat th:nth-child(5) {width:28%}
                }
                @container (min-width:920px) {
                    .f24-layout .widefat :is(th,td) {padding:7px 10px; font-size:13px}
                    .f24-layout .widefat th:nth-child(3) {width:8%}
                    .f24-layout .widefat th:nth-child(5) {width:31%}
                }
                @container (min-width:1160px) {
                    .f24-product {display:grid; grid-template-columns:minmax(0,1fr) max(236px,44%); align-items:center; gap:12px}
                    .f24-product .f24-id-heading {display:block}
                    .f24-layout .widefat th:nth-child(3) {width:8%}
                    .f24-layout .widefat th:nth-child(4) {width:11%}
                    .f24-layout .widefat th:nth-child(5) {width:30%}
                    .f24-layout .widefat th:last-child {width:8%}
                    .f24-layout .f24-actions {gap:8px}
                    .f24-name {font-size:14px}
                }

                .f24-panel {display:flex; flex-direction:column; gap:12px}
                .f24-progress {padding:14px; background:white; border:1px solid #c3c4c7; border-radius:5px; font-variant-numeric:tabular-nums}
                .f24-line {display:flex; justify-content:space-between; align-items:center; gap:5px 12px; flex-wrap:wrap}
                .f24-progress progress {display:block; width:100%; height:12px; margin:10px 0; accent-color:#2271b1}
                .f24-progress[data-state="done"] progress {accent-color:#00834b}
                .f24-progress[data-state="warning"] progress {accent-color:#b85c00}
                .f24-time {color:#50575e; font-size:12px; margin-top:6px}
                .f24-terminal {display:flex; flex-direction:column; background:#1d232b; color:#fff; padding:14px; border-radius:5px; min-height:0}
                .f24-terminal h3 {margin:0; color:white; font-size:14px; border-bottom:1px solid #424b55; padding-bottom:10px}
                #mflowers-log-console {height:300px; overflow-y:auto; overflow-wrap:anywhere; font:12px/1.55 monospace; margin:8px 0; scrollbar-color:#647282 #1d232b}
                #mflowers-log-console > div {padding:3px 0}
                .f24-archive {display:flex; flex-wrap:wrap; gap:6px; align-items:center; border-top:1px solid #424b55; padding-top:10px}
                .f24-cache {border:1px solid #c3c4c7; background:#fff; border-radius:5px; padding:10px 14px; font-size:12px; font-variant-numeric:tabular-nums}
                .f24-cache .f24-line + .f24-line {margin-top:4px; color:#50575e}
                #f24-cache-type {overflow-wrap:anywhere}
                .f24-archive select {min-width:0; flex:1; max-width:100%}
                @media (min-width:1150px) and (min-height:530px) {
                    .f24-layout.has-products {grid-template-columns:minmax(0,3fr) minmax(0,2fr)}
                    .has-products .f24-panel {position:sticky; top:calc(var(--wp-admin--admin-bar--height,32px) + 14px); max-height:calc(100vh - var(--wp-admin--admin-bar--height,32px) - 30px)}
                    .has-products .f24-terminal {height:75vh}
                    .has-products #mflowers-log-console {flex:1; min-height:0}
                }
            </style>
            <div class="f24-layout">
            <div id="mflowers-products-table-wrapper" style="display:none">
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <td class="check-column"><input id="cb-select-all-1" type="checkbox" aria-label="Вибрати всі товари"></td>
                            <th><div class="f24-product"><span>Товар та ID</span><span class="f24-id-heading">Flora24 ID</span></div></th>
                            <th>Ціна</th>
                            <th scope="col" aria-sort="none"><button type="button" id="f24-sort-stock" title="Спочатку в наявності">Наявність <span aria-hidden="true">↕</span></button></th>
                            <th>Статус CRM</th>
                            <th>Дії</th>
                        </tr>
                    </thead>
                    <tbody id="mflowers-products-rows"></tbody>
                </table>
            </div>
            <aside class="f24-panel">
                <div class="f24-progress" hidden>
                    <div class="f24-line"><strong id="f24-stage" role="status"></strong><strong id="f24-percent"></strong></div>
                    <progress id="f24-bar" aria-label="Оброблено товарів"></progress>
                    <div class="f24-line"><span id="f24-count"></span><span id="f24-left"></span></div>
                    <div class="f24-line f24-time"><span id="f24-elapsed"></span><span id="f24-eta"></span></div>
                </div>
                <div class="f24-terminal">
                <h3>Консоль оновлення</h3>
                <div id="mflowers-log-console" tabindex="0" aria-label="Журнал операцій">
                    <span style="color:#bbc6d3">Очікування запуску сканування каталогу…</span>
                </div>
                <div class="f24-archive">
                    <label for="mflowers-log-file-select">Архів</label>
                    <select id="mflowers-log-file-select" style="background: #32373c; color: #fff; border: 1px solid #464b50; padding: 2px 6px; border-radius: 3px;">
                        <?php
                        $log_files = mflowers_flora24_get_log_files();
                        if (!empty($log_files)) {
                            foreach ($log_files as $file) {
                                echo '<option value="' . esc_attr($file) . '">' . esc_html($file) . '</option>';
                            }
                        } else {
                            echo '<option value="">Логів ще немає</option>';
                        }
                        ?>
                    </select>
                    <button type="button" id="mflowers-load-archive-log" class="button button-small" style="background:#007cba; color:#fff; border:none;">Завантажити лог</button>
                </div>
                </div>
                <div class="f24-cache">
                    <div class="f24-line"><strong id="f24-cache-type">Кеш каталогу</strong>
                        <button type="button" class="button button-small" id="f24-clear" disabled>Очистити кеш</button>
                    </div>
                    <div class="f24-line"><span>Каталог</span><span id="f24-products">Перевірка…</span></div>
                    <div class="f24-line"><span>Залишки</span><span id="f24-stock">Перевірка…</span></div>
                </div>
            </aside>
            </div>
        <?php else : ?>
            <div class="notice notice-warning inline" style="margin-top: 15px;"><p>Будь ласка, введіть та збережіть X-API-Key, щоб відкрити доступ до панелі інструментів синхронізації.</p></div>
        <?php endif; ?>
    </div>

    <script type="text/javascript">
    jQuery(document).ready(function($) {
        var scannedProducts = [];
        var dashboardNonce = '<?php echo wp_create_nonce("mflowers_flora24_dashboard_action"); ?>';

        var keyInput = $('#flora24_api_key');
        var keyResult = $('#flora24-key-result');
        keyInput.on('input', function() { keyResult.empty(); });
        var checkButtons = $('#flora24-check-key, #flora24-check-recipes');
        checkButtons.on('click', function() {
            var recipes = this.id === 'flora24-check-recipes';
            var key = keyInput.val().trim();
            if (!key) {
                keyResult.text('Введіть X-API-Key.').css('color', '#b32d2e');
                return;
            }
            checkButtons.prop('disabled', true);
            keyResult.text(recipes ? 'Перевіряємо залишки рецептів у Public API…' : 'Перевіряємо доступ до каталогу…').css('color', '');
            $.post(ajaxurl, {
                action: recipes ? 'mflowers_flora24_check_recipes' : 'mflowers_flora24_check_key',
                _ajax_nonce: dashboardNonce,
                flora24_api_key: key
            }, null, 'json').done(function(response) {
                if (keyInput.val().trim() !== key) return;
                var message = response && response.data && response.data.message;
                keyResult.text(message || 'Неочікувана відповідь WordPress.')
                    .css('color', response && response.success ? '#167334' : '#b32d2e');
            }).fail(function() {
                if (keyInput.val().trim() === key) {
                    keyResult.text('Помилка запиту до WordPress. Оновіть сторінку й повторіть перевірку.').css('color', '#b32d2e');
                }
            }).always(function() { checkButtons.prop('disabled', false); });
        });

        function appendLog(message, color) {
            var $console = $('#mflowers-log-console');
            var time = new Date().toLocaleTimeString();
            var palette = {'#2271b1':'#88caff','#996800':'#ffce73','#dc3232':'#ff9898','#46b450':'#7be0a2'};
            $console.append($('<div>').css('color', palette[color] || color || '#fff').text('[' + time + '] ' + message));
            $console.scrollTop($console[0].scrollHeight);
        }

        $('#mflowers-load-archive-log').on('click', function() {
            var filename = $('#mflowers-log-file-select').val();
            if (!filename) return;

            var $console = $('#mflowers-log-console');
            $console.html('<div style="color:#aaa;">Завантаження файлу ' + filename + '...</div>');

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'mflowers_flora24_read_log_file',
                    filename: filename,
                    _ajax_nonce: dashboardNonce
                },
                success: function(response) {
                    if (response.success) {
                        $console.html('');
                        var lines = response.data.split("\n");
                        $.each(lines, function(i, line) {
                            if (!line.trim()) return;
                            
                            var color = '#fff';
                            if (line.indexOf('успішно') !== -1 || line.indexOf('✓') !== -1 || line.indexOf('оновлено') !== -1) color = '#46b450';
                            if (line.indexOf('Помилка') !== -1 || line.indexOf('Збій') !== -1 || line.indexOf('Не знайдено') !== -1) color = '#dc3232';
                            if (line.indexOf('Запуск') !== -1) color = '#ffb900';
                            if (line.indexOf('Запит') !== -1) color = '#2271b1';

                            $console.append('<div style="color:' + color + ';">' + line + '</div>');
                        });
                        $console.scrollTop($console[0].scrollHeight);
                    } else {
                        var errMsg = (response.data && response.data.message) ? response.data.message : 'Не вдалося прочитати файл логу.';
                        $console.html('<div style="color:#dc3232;">' + errMsg + '</div>');
                    }
                }
            });
        });

        var stockOrder = 'none';
        function sortStock() {
            var tbody = document.getElementById('mflowers-products-rows');
            if (!tbody) return;
            var direction = stockOrder === 'descending' ? -1 : (stockOrder === 'ascending' ? 1 : 0);
            var rows = Array.from(tbody.rows);
            rows.sort(function(a, b) {
                return direction * (a.dataset.stock - b.dataset.stock) || a.dataset.order - b.dataset.order;
            });
            var fragment = document.createDocumentFragment();
            rows.forEach(function(row) { fragment.appendChild(row); });
            tbody.appendChild(fragment);
        }
        $('#f24-sort-stock').on('click', function() {
            stockOrder = stockOrder === 'none' ? 'descending' : (stockOrder === 'descending' ? 'ascending' : 'none');
            $(this).closest('th').attr('aria-sort', stockOrder);
            $(this).find('span').text({descending:'↓', ascending:'↑', none:'↕'}[stockOrder]);
            $(this).attr('title', {descending:'Спочатку відсутні', ascending:'Початковий порядок', none:'Спочатку в наявності'}[stockOrder]);
            sortStock();
        });

        $('#mflowers-scan-products').on('click', function() {
            var $btn = $(this);
            $btn.prop('disabled', true).text('Пошук товарів...');
            $('.f24-progress').prop('hidden', true);
            $('#mflowers-log-console').html('');
            appendLog('Запуск сканування бази даних WooCommerce на наявність Flora24 ID...', '#ffb900');

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: { 
                    action: 'mflowers_flora24_admin_scan',
                    _ajax_nonce: dashboardNonce
                },
                success: function(response) {
                    $btn.prop('disabled', false).html('<span class="dashicons dashicons-search" style="vertical-align: middle; margin-top:-3px;"></span> Знайти товари з Flora24 ID');
                    
                    if (response.success && response.data.length > 0) {
                        scannedProducts = response.data;
                        $('#mflowers-products-rows').html('');
                        
                        $.each(scannedProducts, function(index, item) {
                            var valClass = 'style="color:#46b450; font-weight:bold;"';
                            var valText = '✓ Коректний';

                            if (!item.valid) {
                                valClass = 'style="color:#dc3232; font-weight:bold;"';
                                valText = '⚠ Помилка ID';
                            } else if (item.sync_status === 'not_found') {
                                valClass = 'style="color:#dc3232; font-weight:bold;"';
                                valText = '⚠ Не знайдено в CRM';
                            } else if (item.sync_status === 'unknown_stock') {
                                valClass = 'style="color:#996800; font-weight:bold;"';
                                valText = unknownStockHtml;
                            } else if (item.sync_status === 'synced') {
                                valClass = 'style="color:#00a0d2; font-weight:bold;"';
                                valText = '✓ Синхронізовано';
                            }

                            var row = $('<tr>').attr('id', 'prod-row-' + item.id);
                            $('<th scope="row" class="check-column">').append(
                                $('<input type="checkbox" class="prod-checkbox">').val(item.id).attr('data-flora-id', item.flora_id)
                                    .attr('aria-label', item.title).prop('disabled', !item.valid)
                            ).appendTo(row);
                            var crmId = String(item.flora_id || '').trim().toUpperCase().replace(/^ПРД-/, 'PRD-');
                            var idCell = $('<span class="f24-id">').append(
                                $('<span class="f24-id-text">').text(item.flora_id)
                            );
                            if (item.valid && /^PRD-[A-Z0-9]+(?:-[A-Z0-9]+)*$/.test(crmId)) {
                                $('<a class="f24-crm-link" target="_blank" rel="noopener noreferrer">').attr({
                                    href: 'https://my.flora24.online/products/' + encodeURIComponent(crmId),
                                    title: 'Відкрити товар у Flora24',
                                    'aria-label': 'Відкрити у Flora24 в новій вкладці: ' + item.title
                                }).append('<span class="dashicons dashicons-external" aria-hidden="true"></span>').appendTo(idCell);
                            }
                            var product = $('<div class="f24-product">').append(
                                $('<span>').append(
                                    $('<a class="f24-name" target="_blank" rel="noopener">').attr('href', item.edit_url).text(item.title),
                                    $('<small>').text(' #' + item.id)
                                ),
                                idCell
                            );
                            row.attr('data-stock', item.in_stock ? '1' : '0').attr('data-order', index);
                            $('<td>').append(product).appendTo(row);
                            $('<td>').append($('<strong class="prod-price">').text(item.price + ' грн')).appendTo(row);
                            $('<td class="prod-stock">').html(item.stock).appendTo(row);
                            row.append('<td class="prod-status" ' + valClass + '>' + valText + '</td>');
                            var actions = $('<div class="f24-actions">');
                            function actionButton(cls, icon, label) {
                                $('<button type="button" class="button button-small">').addClass(cls)
                                    .attr({'data-id': item.id, 'data-flora-id': item.flora_id, title: label, 'aria-label': label + ': ' + item.title})
                                    .prop('disabled', !item.valid).append($('<span aria-hidden="true" class="dashicons">').addClass(icon)).appendTo(actions);
                            }
                            actionButton('single-sync-btn', 'dashicons-update', 'Оновити');
                            actionButton('stock-check-btn', 'dashicons-search', 'Перевірити залишок');
                            $('<td>').append(actions).appendTo(row);
                            $('#mflowers-products-rows').append(row);
                        });

                        if (stockOrder !== 'none') sortStock();
                        $('#mflowers-products-table-wrapper').show().parent().addClass('has-products');
                        $('#mflowers-sync-selected, #flora24-absence-options').show();
                        $('#flora24-unknown-absent').prop('checked', false);
                        appendLog('Сканування завершено. Знайдено товарів з ID: ' + scannedProducts.length, '#46b450');
                    } else {
                        $('#mflowers-products-table-wrapper').hide().parent().removeClass('has-products');
                        $('#mflowers-sync-selected, #flora24-absence-options').hide();
                        appendLog('Товарів із заповненим Flora24 ID не знайдено.', '#dc3232');
                    }
                }
            });
        });

        $(document).on('change', '#cb-select-all-1', function() {
            var isChecked = $(this).prop('checked');
            $('.prod-checkbox:not(:disabled)').prop('checked', isChecked).first().trigger('change');
        });

        $(document).on('change', '.prod-checkbox', function() {
            var count = $('.prod-checkbox:checked').length;
            $('#selected-count').text(count);
        });

        var unknownStockHtml = '<div class="f24-warning"><span>⚠ Немає даних про залишок</span><button type="button" class="button button-small mark-absent">Встановити «Немає»</button></div>';
        $(document).on('click', '.mark-absent', function() {
            var btn = $(this);
            var sync = btn.closest('tr').find('.single-sync-btn');
            var id = sync.data('id');
            if (!confirm('Встановити «Немає» для товару ID ' + id + ', якщо Flora24 не поверне залишок?')) return;
            btn.prop('disabled', true);
            startSync([{id: id, flora_id: sync.data('flora-id'), manualAbsent: true}], function() {
                btn.prop('disabled', false);
            });
        });

        $(document).on('click', '.stock-check-btn', function() {
            var btn = $(this), pid = btn.data('id');
            btn.prop('disabled', true);
            appendLog('ID ' + pid + ': запит /v1/stock без зміни товару…', '#2271b1');
            $.post(ajaxurl, {
                action: 'mflowers_flora24_check_stock',
                product_id: pid,
                _ajax_nonce: dashboardNonce
            }).done(function(response) {
                var msg = response.data && response.data.message;
                appendLog('ID ' + pid + ': ' + (msg || 'Помилка відповіді'), response.success ? '#2271b1' : '#dc3232');
            }).fail(function() {
                appendLog('ID ' + pid + ': помилка зв’язку з WordPress', '#dc3232');
            }).always(function() { btn.prop('disabled', false); });
        });

        $(document).on('click', '.single-sync-btn', function() {
            var $btn = $(this);
            var pid = $btn.data('id');
            var fid = $btn.data('flora-id');

            $btn.prop('disabled', true);
            appendLog('Запит API для товару ID ' + pid + ' (Flora ID: ' + fid + ')...', '#2271b1');

            startSync([ {id: pid, flora_id: fid} ], function() {
                $btn.prop('disabled', false);
            });
        });

        var cacheScope = {stock_batch:'', flora_id:''};
        var cacheData = {}, cacheOffset = 0, syncing = 0, clearing = false;
        var storageKey = 'flora24:last:' + location.pathname + ':' + ajaxurl;
        function showCache() {
            var now = Math.floor((Date.now() + cacheOffset) / 1000), live = false;
            function line(entry, fallback) {
                if (!entry) return fallback;
                var source = {cache:'З кешу', api:'З API', stored:'У кеші'}[entry.source];
                if (!entry.expires) return source;
                if (entry.expires <= now) return 'Термін кешу сплив';
                live = true;
                return source + ' · ще ' + duration((entry.expires - now) * 1000);
            }
            $('#f24-cache-type').text(cacheScope.stock_batch ? 'Кеш масового запуску' :
                (cacheScope.flora_id ? 'Кеш · ' + cacheScope.flora_id : 'Кеш каталогу'));
            $('#f24-products').text(line(cacheData.products, 'Без кешу'));
            $('#f24-stock').text(line(cacheData.stock, cacheScope.stock_batch ? 'Без кешу' : 'Прямий запит до API'));
            $('#f24-clear').prop('disabled', !live || syncing > 0 || clearing);
        }
        function updateCache(data) {
            cacheData = data.cache || {};
            cacheOffset = data.server_time * 1000 - Date.now();
            showCache();
        }
        function cacheRequest(clear) {
            var scope = cacheScope;
            if (clear) {
                clearing = true;
                showCache();
            }
            $.post(ajaxurl, $.extend({}, scope, {action:'mflowers_flora24_cache', _ajax_nonce:dashboardNonce, clear:clear ? '1' : '0'}))
                .done(function(response) {
                    if (scope !== cacheScope) return;
                    if (response.success) {
                        updateCache(response.data);
                        if (clear) appendLog('Кеш очищено. Товари не змінено.', '#46b450');
                    } else appendLog(response.data && response.data.message || 'Кеш недоступний.', '#dc3232');
                }).fail(function() {
                    appendLog('Помилка запиту до кешу WordPress.', '#dc3232');
                }).always(function() {
                    if (clear) clearing = false;
                    showCache();
                });
        }
        if ($('#f24-clear').length) {
            try {
                var saved = JSON.parse(sessionStorage.getItem(storageKey));
                if (saved && typeof saved.stock_batch === 'string' && typeof saved.flora_id === 'string') cacheScope = saved;
            } catch (e) {}
            cacheRequest(false);
            setInterval(showCache, 1000);
            $('#f24-clear').on('click', function() {
                var question = cacheScope.stock_batch ? 'Очистити каталог і залишки цього запуску?' : 'Очистити спільний каталог та кеш вибраного товару?';
                if (!syncing && !clearing && confirm(question + ' Товари не зміняться.')) cacheRequest(true);
            });
        }

        var run;
        function duration(ms) {
            var s = Math.max(0, Math.ceil(ms / 1000));
            function pad(n) { return ('0' + n).slice(-2); }
            return (s >= 3600 ? Math.floor(s / 3600) + ':' : '') + pad(Math.floor(s / 60) % 60) + ':' + pad(s % 60);
        }

        function renderProgress() {
            var now = Date.now(), left = run.total - run.done;
            var waiting = run.resume > now;
            var stage = run.end || (waiting ? 'Пауза API' : run.stage);
            var eta = 'Оцінюємо час…';
            if (waiting) eta = 'Повтор через ' + duration(run.resume - now);
            else if (run.end) eta = 'Помилок: ' + run.errors;
            else if (run.last && run.samples >= 3) {
                var estimate = run.work / run.samples * left - (now - run.last);
                eta = estimate > 0 ? 'Ще ≈ ' + duration(estimate) : 'Уточнюємо час…';
            }
            if ($('#f24-stage').text() !== stage) $('#f24-stage').text(stage);
            $('#f24-percent').text(Math.floor(run.done * 100 / run.total) + '%');
            $('#f24-bar').prop('max', run.total);
            if (!run.done && !run.end) $('#f24-bar').removeAttr('value');
            else $('#f24-bar').val(run.done);
            $('#f24-count').text('Оброблено ' + run.done + ' з ' + run.total);
            $('#f24-left').text('Залишилось: ' + left);
            $('#f24-elapsed').text('Минуло ' + duration(now - run.start));
            $('#f24-eta').text(eta);
        }

        function startProgress(total) {
            run = {total:total, done:0, start:Date.now(), stage:'Завантаження каталогу', samples:0, work:0, errors:0};
            $('.f24-progress').prop('hidden', false).attr('data-state', 'running');
            $('#mflowers-scan-products, #mflowers-load-archive-log').prop('disabled', true);
            $('#mflowers-products-table-wrapper').prop('inert', true);
            renderProgress();
            run.timer = setInterval(renderProgress, 1000);
        }

        function advanceProgress(remaining, errors) {
            var done = run.total - remaining;
            if (done === run.done) return;
            var now = Date.now();
            // Skip initial catalog download and any request interrupted by a retry.
            if (run.last) {
                run.work += now - run.last;
                run.samples++;
            }
            run.last = now;
            run.done = done;
            run.errors = errors;
            run.stage = 'Оновлення товарів';
            renderProgress();
        }

        function finishProgress(stopped) {
            clearInterval(run.timer);
            run.end = stopped ? 'Чергу зупинено' : (run.errors ? 'Завершено з помилками' : 'Синхронізацію завершено');
            run.resume = 0;
            $('.f24-progress').attr('data-state', stopped || run.errors ? 'warning' : 'done');
            $('#mflowers-scan-products, #mflowers-load-archive-log').prop('disabled', false);
            $('#mflowers-products-table-wrapper').prop('inert', false);
            renderProgress();
        }

        $('#mflowers-sync-selected').on('click', function() {
            var itemsToSync = [];
            $('.prod-checkbox:checked').each(function() {
                itemsToSync.push({
                    id: $(this).val(),
                    flora_id: $(this).data('flora-id')
                });
            });

            if (itemsToSync.length === 0) {
                alert('Будь ласка, виберіть хоча б один товар!');
                return;
            }

            var absenceOption = $('#flora24-unknown-absent');
            if (absenceOption.prop('checked')) {
                if (!confirm('Вибрано товарів: ' + itemsToSync.length + '. Букети без даних про залишок отримають статус «Немає», навіть якщо їх можна зібрати. Продовжити?')) return;
                itemsToSync.forEach(function(item) { item.unknownAbsent = true; });
                appendLog('Для вибраних букетів без даних про залишок буде встановлено «Немає».', '#996800');
            }
            absenceOption.prop('checked', false).prop('disabled', true);
            $('#mflowers-sync-selected').prop('disabled', true).text('Обробка...');
            appendLog('Запуск масової синхронізації для ' + itemsToSync.length + ' товарів...', '#ffb900');
            
            startProgress(itemsToSync.length);
            var batchId = Date.now().toString(36) + Math.random().toString(36).slice(2);
            startSync(itemsToSync, function(pending) {
                finishProgress(pending.length > 0);
                absenceOption.prop('disabled', false);
                $('#mflowers-sync-selected').prop('disabled', false)
                    .html('Синхронізувати вибрані (<span id="selected-count">0</span>)');
                $('.prod-checkbox').prop('checked', false);
                pending.forEach(function(item) {
                    $('#prod-row-' + item.id + ' .prod-checkbox').prop('checked', true);
                });
                $('#selected-count').text(pending.length);
                $('#cb-select-all-1').prop('checked', false);
            }, batchId);
        });

        function startSync(items, callback, batch) {
            batch = batch || '';
            syncing++;
            cacheScope = {stock_batch:batch, flora_id:batch ? '' : String(items[0].flora_id)};
            cacheData = {};
            try { sessionStorage.setItem(storageKey, JSON.stringify(cacheScope)); } catch (e) {}
            showCache();
            syncProductBatch(items, function(pending) {
                syncing--;
                if (!syncing && stockOrder !== 'none') sortStock();
                showCache();
                callback(pending);
            }, 0, 0, batch);
        }

        function syncProductBatch(items, callback, failures, retries, batch) {
            failures = failures || 0;
            retries = retries || 0;
            if (batch) advanceProgress(items.length, failures);
            if (items.length === 0) {
                if (failures) {
                    appendLog('Обробку завершено з помилками: ' + failures, '#dc3232');
                } else {
                    appendLog('Пакетна обробка черги завершена успішно.', '#46b450');
                }
                callback([]);
                return;
            }

            var currentItem = items.shift();
            var row = $('#prod-row-' + currentItem.id);
            row.css('background-color', '#f0f6fa');

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'mflowers_flora24_execute_single_sync',
                    product_id: currentItem.id,
                    flora_id: currentItem.flora_id,
                    stock_batch: batch,
                    manual_absent: currentItem.manualAbsent ? '1' : '0',
                    unknown_absent: currentItem.unknownAbsent ? '1' : '0',
                    _ajax_nonce: dashboardNonce
                },
                success: function(response) {
                    row.css('background-color', '');
                    if (response.data && response.data.cache && cacheScope.stock_batch === batch &&
                        (batch || cacheScope.flora_id === String(currentItem.flora_id))) updateCache(response.data);
                    if (response.success) {
                        row.find('.prod-price').text(response.data.price + ' грн').css('color', '#46b450');
                        row.attr('data-stock', response.data.in_stock ? '1' : '0');
                        row.find('.prod-stock').html(response.data.stock_html);
                        row.find('.prod-status').text('✓ Синхронізовано').css({'color': '#00a0d2', 'font-weight': 'bold'});
                        
                        appendLog('Товар [' + response.data.title + '] оновлено: ' + response.data.log_changes, '#46b450');
                    } else {
                        var msg = (response.data && response.data.message) ? response.data.message : 'Помилка';
                        if (response.data && response.data.stop_batch) {
                            items.unshift(currentItem);
                            if (response.data.status_code === 'flora_search') {
                                if (batch) {
                                    run.stage = msg.indexOf('/v1/stock') === 0 ? 'Завантаження залишків' : 'Завантаження каталогу';
                                    run.last = 0;
                                    renderProgress();
                                }
                                appendLog(msg, '#2271b1');
                                setTimeout(function() { syncProductBatch(items, callback, failures, 0, batch); }, 250);
                                return;
                            }
                            var delay = response.data.retry_after;
                            if (response.data.status_code === 'flora_rate_limit' && retries < 3 && delay > 0 && delay <= 900) {
                                if (batch) {
                                    run.resume = Date.now() + delay * 1000;
                                    run.last = 0;
                                    renderProgress();
                                }
                                appendLog('Чергу призупинено (HTTP 429). Автоповтор через ' + delay + ' с. Залиште сторінку відкритою.', '#996800');
                                setTimeout(function() {
                                    syncProductBatch(items, callback, failures, retries + 1, batch);
                                }, delay * 1000);
                            } else {
                                appendLog((batch ? 'Чергу зупинено. Залишилося: ' + items.length + '. ' : 'ID ' + currentItem.id + '. ') + msg, '#dc3232');
                                callback(items);
                            }
                            return;
                        }
                        failures++;
                        if (response.data && response.data.status_code === 'stock_invalid') {
                            row.find('.prod-status').text('⚠ Перевірте залишки').css('color', '#b32d2e');
                        }
                        if (response.data && response.data.status_code === 'unknown_stock') {
                            row.find('.prod-price').text(response.data.price + ' грн');
                            row.find('.prod-status').html(unknownStockHtml).css('color', '#996800');
                        }
                        if (response.data && response.data.status_code === 'not_found') {
                            row.find('.prod-status').text('⚠ Не знайдено в CRM').css({'color': '#dc3232', 'font-weight': 'bold'});
                        }
                        appendLog('Помилка оновлення ID ' + currentItem.id + ': ' + msg, '#dc3232');
                    }
                    syncProductBatch(items, callback, failures, 0, batch);
                },
                error: function() {
                    row.css('background-color', '');
                    appendLog('Збій мережі при обробці ID ' + currentItem.id, '#dc3232');
                    syncProductBatch(items, callback, failures + 1, 0, batch);
                }
            });
        }
    });
    </script>
    <?php
}

// =========================================================================
// 2. PRODUCT EDIT PAGE METABOX FIELDS
// =========================================================================

// Display Flora24 ID directly under SKU field
add_action('woocommerce_product_options_sku', function() {
    woocommerce_wp_text_input([
        'id'            => '_flora24_id',
        'label'         => __('Flora24 ID', 'mflowers'),
        'desc_tip'      => 'true',
        'description'   => __('Уникальный идентификатор товара из CRM Flora24 (например, PRD-...)', 'mflowers'),
        'type'          => 'text',
        'wrapper_class' => 'form-row form-row-full',
    ]);
});

// Save Flora24 ID on product update
add_action('woocommerce_admin_process_product_object', function($product) {
    if (isset($_POST['_flora24_id'])) {
        $product->update_meta_data('_flora24_id', sanitize_text_field($_POST['_flora24_id']));
    }
});

// =========================================================================
// 3. PRODUCTS LIST QUICK EDIT COLUMN
// =========================================================================

// Add quick custom column right after 'name'
add_filter('manage_edit-product_columns', function($columns) {
    $new_columns = [];

    foreach ($columns as $key => $title) {
        $new_columns[$key] = $title;
        if ($key === 'name') {
            $new_columns['flora24_id_col'] = 'Flora24 ID';
        }
    }

    return $new_columns;
}, 20);

// Render inline text input inside custom column
add_action('manage_product_posts_custom_column', function($column, $post_id) {
    if ($column === 'flora24_id_col') {
        $flora_id = get_post_meta($post_id, '_flora24_id', true);
        
        echo '<input type="text" 
                     class="mflowers-quick-flora-id" 
                     data-product-id="' . esc_attr($post_id) . '" 
                     value="' . esc_attr($flora_id) . '" 
                     placeholder="PRD-..." 
                     style="width: 100%; max-width: 180px; padding: 4px 8px; border-radius: 4px; border: 1px solid #ccd0d4;" />';
        
        echo '<span class="sync-status-' . esc_attr($post_id) . '" style="display:block; font-size:11px; margin-top:3px; min-height:15px;"></span>';
    }
}, 10, 2);

// Handle inline quick-edit AJAX requests (with Nonce check)
add_action('wp_ajax_mflowers_save_quick_flora_id', function() {
    check_ajax_referer('mflowers_quick_edit_id_nonce', '_ajax_nonce');

    if (!current_user_can('edit_products')) {
        wp_send_json_error(['message' => 'No permission'], 403);
    }

    $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    $flora_id   = isset($_POST['flora_id']) ? sanitize_text_field($_POST['flora_id']) : '';

    if ($product_id > 0) {
        update_post_meta($product_id, '_flora24_id', $flora_id);
        delete_post_meta($product_id, '_flora24_sync_status'); // clear sync state on id change
        wp_send_json_success(['message' => 'Збережено!']);
    }

    wp_send_json_error(['message' => 'Invalid data'], 400);
});

// Enqueue quick-edit inline javascript asset into admin footer
add_action('admin_print_footer_scripts', function() {
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'edit-product') {
        return;
    }
    ?>
    <script type="text/javascript">
    jQuery(document).ready(function($) {
        var quickEditNonce = '<?php echo wp_create_nonce("mflowers_quick_edit_id_nonce"); ?>';

        $(document).on('change', '.mflowers-quick-flora-id', function() {
            var $input = $(this);
            var productId = $input.data('product-id');
            var floraId = $input.val();
            var $status = $('.sync-status-' + productId);

            $status.text('Зберігаю...').css('color', '#666');
            $input.css('border-color', '#3582c4');

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'mflowers_save_quick_flora_id',
                    product_id: productId,
                    flora_id: floraId,
                    _ajax_nonce: quickEditNonce
                },
                success: function(response) {
                    if (response.success) {
                        $status.text('✓ Збережено').css('color', '#46b450');
                        $input.css('border-color', '#46b450');
                        
                        setTimeout(function() {
                            $status.text('');
                            $input.css('border-color', '#ccd0d4');
                        }, 2000);
                    } else {
                        $status.text('Помилка').css('color', '#dc3232');
                        $input.css('border-color', '#dc3232');
                    }
                },
                error: function() {
                    $status.text('Помилка мережі').css('color', '#dc3232');
                    $input.css('border-color', '#dc3232');
                }
            });
        });
    });
    </script>
    <?php
});

// =========================================================================
// 4. AJAX ACTIONS & AJAX CORE HANDLERS
// =========================================================================

// AJAX: Render log file inside modern custom dashboard terminal (Strict validation rules added)
add_action('wp_ajax_mflowers_flora24_read_log_file', 'mflowers_flora24_read_log_file_handler');
function mflowers_flora24_read_log_file_handler() {
    check_ajax_referer('mflowers_flora24_dashboard_action', '_ajax_nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'No access'], 403);

    $filename = isset($_POST['filename']) ? sanitize_text_field($_POST['filename']) : '';
    
    // Strict filename format validation rule (prevents path traversal completely)
    if (!preg_match('/^sync-\d{4}-\d{2}-\d{2}\.log$/', $filename)) {
        wp_send_json_error(['message' => 'Некоректний формат імені файлу.']);
    }

    $upload_dir = wp_upload_dir();
    $file_path  = path_join($upload_dir['basedir'], 'flora24-logs/' . $filename);

    if (file_exists($file_path)) {
        // Safe memory allocation check constraint limit
        $filesize = filesize($file_path);
        if ($filesize > 2 * MB_IN_BYTES) {
            wp_send_json_error(['message' => 'Файл занадто великий для відображення (> 2MB). Будь ласка, завантажте його через FTP/SSH.']);
        }

        $content = file_get_contents($file_path);
        wp_send_json_success($content);
    } else {
        wp_send_json_error(['message' => 'Файл не знайдено.']);
    }
}

// AJAX: Scan matching WooCommerce catalog products
add_action('wp_ajax_mflowers_flora24_admin_scan', 'mflowers_flora24_admin_scan_handler');
function mflowers_flora24_admin_scan_handler() {
    check_ajax_referer('mflowers_flora24_dashboard_action', '_ajax_nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'No access'], 403);

    $products_query = new WP_Query([
        'post_type'      => 'product',
        'posts_per_page' => -1,
        'meta_query'     => [
            ['key' => '_flora24_id', 'compare' => 'EXISTS'],
            ['key' => '_flora24_id', 'value' => '', 'compare' => '!=']
        ]
    ]);

    $data = [];
    if ($products_query->have_posts()) {
        while ($products_query->have_posts()) {
            $products_query->the_post();
            $product = wc_get_product(get_the_ID());
            if (!$product) continue;

            $flora_id = trim(get_post_meta($product->get_id(), '_flora24_id', true));
            $is_valid = (bool) preg_match('/^(PRD|ПРД)-.+$/ui', $flora_id);
            $sync_status = get_post_meta($product->get_id(), '_flora24_sync_status', true);

            $in_stock = $product->is_in_stock();
            $data[] = [
                'id'          => $product->get_id(),
                'title'       => $product->get_name(),
                'flora_id'    => $flora_id,
                'price'       => $product->get_regular_price(),
                'in_stock'    => $in_stock,
                'stock'       => $in_stock ? '<span style="color:#46b450;">В наявності</span>' : '<span style="color:#dc3232;">Немає</span>',
                'valid'       => $is_valid,
                'sync_status' => $sync_status ? $sync_status : 'pending',
                'edit_url'    => get_edit_post_link($product->get_id())
            ];
        }
        wp_reset_postdata();
    }
    wp_send_json_success($data);
}

// AJAX: Handle synchronous processing queue for products updates (Mutex lock + optimization cache added)
function mflowers_flora24_normalize_id($id) {
    return strtolower(preg_replace('/^ПРД-/iu', 'prd-', trim($id)));
}

add_action('wp_ajax_mflowers_flora24_check_recipes', 'mflowers_flora24_check_recipes');
function mflowers_flora24_check_recipes() {
    check_ajax_referer('mflowers_flora24_dashboard_action', '_ajax_nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'No access'], 403);

    $key = sanitize_text_field(wp_unslash($_POST['flora24_api_key'] ?? ''));
    if ($key === '') wp_send_json_error(['message' => 'Введіть X-API-Key.']);

    $page = mflowers_flora24_page($key, 100, '', false, true, '', 'recipe');
    if (is_wp_error($page)) wp_send_json_error(['message' => $page->get_error_message()]);
    $known = 0;
    $available = 0;
    foreach ($page['items'] as $row) {
        if (($row['productType'] ?? '') !== 'recipe' || empty($row['productId'])) continue;
        $qty = mflowers_flora24_stock_qty($row);
        if ($qty === null || $qty === false) continue;
        $known++;
        if ($qty > 0) $available++;
    }
    $count = count($page['items']);
    $message = "Перша сторінка /v1/stock: рецептів — $count, з відомим залишком — $known, доступних — $available.";
    if (!$known) wp_send_json_error(['message' => $message]);
    wp_send_json_success(['message' => $message]);
}

add_action('wp_ajax_mflowers_flora24_check_key', 'mflowers_flora24_check_key');
function mflowers_flora24_check_key() {
    check_ajax_referer('mflowers_flora24_dashboard_action', '_ajax_nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'No access'], 403);

    $key = sanitize_text_field(wp_unslash($_POST['flora24_api_key'] ?? ''));
    if ($key === '') wp_send_json_error(['message' => 'Введіть X-API-Key.']);

    // Always check the entered key against Flora24, even if the sync cache is warm.
    $page = mflowers_flora24_page($key, 1);
    if (is_wp_error($page)) wp_send_json_error(['message' => $page->get_error_message()]);

    $message = 'Ключ працює. Доступ до каталогу Flora24 підтверджено.';
    if (isset($page['totalCount']) && is_int($page['totalCount'])) {
        $message .= ' Товарів у каталозі: ' . $page['totalCount'] . '.';
    }
    wp_send_json_success(['message' => $message]);
}

function mflowers_flora24_rate_error($seconds) {
    return new WP_Error('flora_rate_limit', "Ліміт запитів Flora24 (HTTP 429). Повторіть через $seconds с.", $seconds);
}

function mflowers_flora24_retry_delay($value) {
    $value = trim((string) $value);
    if (preg_match('/^[0-9]+$/', $value)) return max(1, (int) $value);
    $date = $value === '' ? false : strtotime($value);
    return $date === false ? 60 : max(1, $date - time());
}

function mflowers_flora24_page($api_key, $size, $token = '', $cron = false, $stock = false, $filter_id = '', $types = '') {
    $limit_key = 'flora24_limit_' . hash('sha256', $api_key);
    $wait = (int) get_transient($limit_key) - time();
    if ($wait > 0) return mflowers_flora24_rate_error($wait);

    $resource = $stock ? 'stock' : 'products';
    $url = "https://api.flora24.online/v1/{$resource}?pageSize=" . (int) $size;
    if ($stock && $types !== '') $url .= '&productTypes=' . rawurlencode($types);
    if ($stock && $filter_id !== '') $url .= '&productIds=' . rawurlencode($filter_id);
    if ($token !== '') $url .= '&pageToken=' . rawurlencode($token);

    $response = wp_remote_get($url, [
        'headers' => [
            'X-API-Key'        => $api_key,
            'X-Client-Name'    => $cron ? 'mflowers-wp-cron-sync' : 'mflowers-wp-sync',
            'X-Client-Version' => '1.6.16',
            'Accept'           => 'application/json',
        ],
        'redirection' => 0,
        'timeout' => $cron ? 30 : 15,
    ]);
    if (is_wp_error($response)) {
        return new WP_Error('flora_network', '/v1/' . $resource . ': Не вдалося з’єднатися з Flora24. Перевірте зв’язок із сервером.');
    }

    $code = wp_remote_retrieve_response_code($response);
    // Log only known quota headers, never request credentials or response bodies.
    $quota = [];
    foreach (['Retry-After', 'RateLimit', 'RateLimit-Policy', 'RateLimit-Limit', 'RateLimit-Remaining',
              'RateLimit-Reset', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $name) {
        $value = wp_remote_retrieve_header($response, strtolower($name));
        if (is_string($value) && $value !== '') {
            $quota[$name] = substr(sanitize_text_field($value), 0, 160);
        }
    }
    if ($quota || $code === 429) {
        $details = $quota ? wp_json_encode($quota) : 'Заголовки ліміту відсутні';
        mflowers_flora24_write_log_file("Flora24 HTTP $code | $details");
    }
    if ($code === 429) {
        $delay = mflowers_flora24_retry_delay($quota['Retry-After'] ?? '');
        set_transient($limit_key, time() + $delay, $delay);
        return mflowers_flora24_rate_error($delay);
    }
    if ($code !== 200) {
        $errors = [
            401 => 'Flora24 не прийняла ключ. Перевірте X-API-Key.',
            403 => 'Flora24 заборонила доступ до каталогу. Перевірте права ключа.',
        ];
        $message = $errors[$code] ?? 'Помилка відповіді сервера Flora24.';
        return new WP_Error('flora_http', "/v1/{$resource}: $message (HTTP $code)");
    }

    $raw = wp_remote_retrieve_body($response);
    $body = json_decode($raw, true);
    $error = json_last_error();
    $path = "/v1/{$resource} HTTP {$code}";
    if ($error !== JSON_ERROR_NONE) {
        return new WP_Error('flora_json', "$path: " . json_last_error_msg() . ' (' . strlen($raw) . ' байт).');
    }
    // A filtered empty object is inconclusive, never a numeric zero.
    if ($stock && $filter_id !== '' && $token === '' && is_array($body)
        && substr(ltrim($raw), 0, 1) === '{'
        && !array_diff(array_keys($body), ['items', 'totalCount', 'nextPageToken'])
        && !isset($body['items']) && ($body['totalCount'] ?? 0) === 0 && ($body['nextPageToken'] ?? '') === '') {
        return ['items' => [], 'totalCount' => 0, '_empty_response' => true];
    }
    $list = $stock ? 'items' : 'products';
    if (!isset($body[$list]) || !is_array($body[$list])) {
        $keys = is_array($body) ? implode(', ', array_slice(array_keys($body), 0, 8)) : gettype($body);
        $keys = substr(preg_replace('/[^a-zA-Z0-9_, ]/', '', $keys), 0, 100);
        return new WP_Error('flora_json', "$path: очікувався масив $list. Поля: [$keys].");
    }
    return $body;
}

// Flora24 omits zero qty. A missing recipe row is still unknown.
// unfulfilledQty belongs to the store and can repeat across warehouses.
function mflowers_flora24_recipe_qty($row) {
    $warehouses = array_key_exists('warehouses', $row) ? $row['warehouses'] : [];
    if (!is_array($warehouses)) return false;
    $sum = 0.0;
    $held = null;
    $seen = [];
    foreach ($warehouses as $warehouse) {
        $id = $warehouse['warehouseId'] ?? null;
        if (!is_string($id) || trim($id) === '' || isset($seen[$id])) return null;
        $seen[$id] = true;
        $warehouse += ['qty' => 0, 'unfulfilledQty' => 0];
        foreach (['qty', 'unfulfilledQty'] as $field) {
            $value = $warehouse[$field];
            if (!is_numeric($value) || !is_finite((float) $value) || $value < 0) return false;
        }
        $sum += (float) $warehouse['qty'];
        $reserved = (float) $warehouse['unfulfilledQty'];
        if ($held !== null && $held !== $reserved) return null;
        $held = $reserved;
    }
    if (!$warehouses) {
        // Positive aggregate alone cannot establish how many are held.
        $row += ['qty' => 0];
        if (!is_numeric($row['qty']) || !is_finite((float) $row['qty']) || $row['qty'] < 0) return false;
        return (float) $row['qty'] === 0.0 ? 0.0 : null;
    }
    return is_finite($sum) ? max(0.0, $sum - $held) : false;
}


function mflowers_flora24_stock_qty($row) {
    if (($row['productType'] ?? '') === 'recipe') return mflowers_flora24_recipe_qty($row);
    $qty = $row['qty'] ?? null;
    if ($qty !== null) return is_numeric($qty) && is_finite((float) $qty) ? (float) $qty : false;
    if (empty($row['warehouses']) || !is_array($row['warehouses'])) return null;
    $sum = 0.0;
    $seen = [];
    foreach ($row['warehouses'] as $warehouse) {
        $id = $warehouse['warehouseId'] ?? null;
        $value = $warehouse['qty'] ?? null;
        if (!is_string($id) || $id === '' || isset($seen[$id])) return null;
        if ($value === null) return null;
        if (!is_numeric($value) || !is_finite((float) $value)) return false;
        $seen[$id] = true;
        $sum += (float) $value;
    }
    return round($sum, 3);
}

// Only expose cache metadata, never the maps or their storage keys.
function mflowers_flora24_cache_keys($api_key, $stock, $batch, $target = '') {
    $resource = $stock ? ':stock:v6:' : ':products';
    $scope = $batch !== '' ? ':batch:' . $batch : '';
    $suffix = hash('sha256', $api_key . $resource . $scope);
    if ($target !== '') {
        $key = hash('sha256', $suffix . ':' . $target);
        return ['flora24_one_v7_' . $key, 'flora24_find_' . $key];
    }
    return ['mflowers_flora24_catalog_v7_' . $suffix, 'flora24_progress_v5_' . $suffix];
}

function mflowers_flora24_cache_read($key, &$info) {
    $entry = get_transient($key);
    if (!is_array($entry['map'] ?? null) || ($entry['expires'] ?? 0) <= time()) return false;
    $info = ['source' => 'cache', 'expires' => $entry['expires']];
    return $entry['map'];
}

function mflowers_flora24_cache_write($key, $map, $ttl, &$info) {
    $expires = time() + $ttl;
    $saved = set_transient($key, compact('map', 'expires'), $ttl);
    $info = ['source' => 'api', 'expires' => $saved ? $expires : 0];
}

add_action('wp_ajax_mflowers_flora24_cache', 'mflowers_flora24_cache_handler');
function mflowers_flora24_cache_handler() {
    check_ajax_referer('mflowers_flora24_dashboard_action', '_ajax_nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'No access'], 403);
    $api_key = get_option('mflowers_flora24_api_key', '');
    $batch = $_POST['stock_batch'] ?? '';
    $id = $_POST['flora_id'] ?? '';
    if (!$api_key || !is_string($batch) || !preg_match('/^[a-z0-9]{0,40}$/D', $batch) || !is_string($id)) {
        wp_send_json_error(['message' => 'Невірні параметри.']);
    }
    $clear = ($_POST['clear'] ?? '') === '1';
    if ($clear && get_transient('mflowers_flora24_sync_lock')) {
        wp_send_json_error(['message' => 'Триває синхронізація. Спробуйте пізніше.']);
    }
    $target = $batch === '' ? mflowers_flora24_normalize_id(sanitize_text_field($id)) : '';
    $keys = ['products' => [mflowers_flora24_cache_keys($api_key, false, $batch)[0]]];
    if ($target !== '') $keys['products'][] = mflowers_flora24_cache_keys($api_key, false, '', $target)[0];
    if ($batch !== '') $keys['stock'] = [mflowers_flora24_cache_keys($api_key, true, $batch)[0]];
    $info = [];
    foreach ($keys as $name => $candidates) {
        foreach ($candidates as $key) {
            if ($clear) delete_transient($key);
            if (mflowers_flora24_cache_read($key, $info[$name]) !== false) {
                if ($clear) wp_send_json_error(['message' => 'Не вдалося очистити кеш.']);
                $info[$name]['source'] = 'stored';
                break;
            }
        }
    }
    wp_send_json_success(['cache' => $info, 'server_time' => time()]);
}

// Only cache a complete catalog. Missing pages must never produce "not_found".
function mflowers_flora24_catalog($api_key, $cron = false, $stock = false, $batch = '', $filter_id = '', &$info = null) {
    list($cache_key, $progress_key) = mflowers_flora24_cache_keys($api_key, $stock, $batch);
    $cache_ttl = ($batch !== '' ? 60 : 15) * MINUTE_IN_SECONDS;
    $cacheable = !$stock || $batch !== '';
    if ($cacheable) {
        $cached = mflowers_flora24_cache_read($cache_key, $info);
        if (is_array($cached)) return $cached;
    }

    $target = !$stock && $filter_id !== '' ? mflowers_flora24_normalize_id($filter_id) : '';
    if ($target !== '') {
        // Keep partial results separate from the complete batch catalog.
        list($cache_key, $progress_key) = mflowers_flora24_cache_keys($api_key, false, '', $target);
        $cached = mflowers_flora24_cache_read($cache_key, $info);
        if (is_array($cached)) return $cached;
    }
    $pages = 0;
    // Never expose a partial map to WooCommerce. Resume at the rejected page.
    $state = ($cacheable || $cron) ? get_transient($progress_key) : false;
    $map = $state['map'] ?? [];
    $seen = $state['seen'] ?? [];
    $token = $state['token'] ?? '';
    $total = $state['total'] ?? null;
    $unidentified = $state['unidentified'] ?? 0;
    do {
        if ($token !== '') sleep(1);
        $body = mflowers_flora24_page($api_key, 100, $token, $cron, $stock, $filter_id);
        if (is_wp_error($body)) {
            if (($cacheable || $cron) && $body->get_error_code() === 'flora_rate_limit' && $token !== '') {
                $ttl = (int) $body->get_error_data() + DAY_IN_SECONDS;
                set_transient($progress_key, compact('map', 'seen', 'token', 'total', 'unidentified'), $ttl);
            } elseif ($body->get_error_code() !== 'flora_rate_limit') {
                delete_transient($progress_key);
            }
            return $body;
        }
        if ($stock && $filter_id !== '' && !empty($body['_empty_response']) && !$body['items']) {
            return [mflowers_flora24_normalize_id($filter_id) => null];
        }
        if ($state) {
            delete_transient($progress_key);
            $state = false;
        }
        if ($stock && array_key_exists('totalCount', $body) &&
            (!is_int($body['totalCount']) || $body['totalCount'] < 0)) {
            return new WP_Error('flora_count', 'Некоректна кількість залишків Flora24.');
        }
        if (isset($body['totalCount'])) {
            $total = max((int) $body['totalCount'], (int) $total);
        }

        foreach ($body[$stock ? 'items' : 'products'] as $item) {
            if ($stock) {
                $raw_id = $item['productId'] ?? null;
                if (!is_string($raw_id) || trim($raw_id) === '') {
                    if ($filter_id !== '') return new WP_Error('flora_stock', '/v1/stock: відсутній productId.');
                    $unidentified++;
                    continue;
                }
                $qty = mflowers_flora24_stock_qty($item);
                $id = mflowers_flora24_normalize_id($raw_id);
                if (array_key_exists($id, $map) || ($filter_id !== '' && $id !== mflowers_flora24_normalize_id($filter_id))) {
                    return new WP_Error('flora_stock_id', 'Неочікуваний ID у залишках Flora24.');
                }
                if ($qty === false && $filter_id !== '') {
                    return new WP_Error('flora_stock', '/v1/stock: некоректні дані залишків.');
                }
                $map[$id] = $qty;
                continue;
            }
            if (!isset($item['id']) || !is_string($item['id']) || trim($item['id']) === '') {
                return new WP_Error('flora_id', 'Некоректний ID товару в каталозі Flora24.');
            }
            $id = mflowers_flora24_normalize_id($item['id']);
            $map[$id] = array_intersect_key($item, ['id' => true, 'price' => true, 'active' => true, 'type' => true, 'showOnWebsite' => true]);
        }

        if ($target !== '' && isset($map[$target])) {
            $one = [$target => $map[$target]];
            mflowers_flora24_cache_write($cache_key, $one, $cache_ttl, $info);
            return $one;
        }
        $token = $body['nextPageToken'] ?? '';
        if (!is_string($token) || isset($seen[$token])) {
            return new WP_Error('flora_token', 'Помилка переходу між сторінками Flora24.');
        }
        $seen[$token] = true;
        if (!$cron && $cacheable && $token !== '' && ++$pages >= 5) {
            set_transient($progress_key, compact('map', 'seen', 'token', 'total', 'unidentified'), 5 * MINUTE_IN_SECONDS);
            $label = $stock ? '/v1/stock: залишки' : '/v1/products: каталог';
            $progress = (count($map) + $unidentified) . ($total !== null ? " / {$total}" : '');
            return new WP_Error('flora_search', "{$label} — завантажено {$progress}. Продовжую…");
        }
    } while ($token !== '');

    if ($total !== null && ($stock ? count($map) + $unidentified !== $total : count($map) < $total)) {
        return new WP_Error('flora_incomplete', 'Каталог Flora24 завантажено не повністю.');
    }
    if ($stock && $unidentified) {
        if (!$map) return new WP_Error('flora_stock', '/v1/stock: у всіх записах відсутній productId.');
        // Unmatched products cannot safely be treated as absent when a row has no ID.
        $map['__missing_id'] = $unidentified;
    }
    if ($target !== '') return [];
    if ($cacheable) mflowers_flora24_cache_write($cache_key, $map, $cache_ttl, $info);
    return $map;
}

// Only services bypass the stock lookup. Recipes may have no direct stock row.
function mflowers_flora24_availability($item, $stocks) {
    $active = ($item['active'] ?? false) === true;
    $detail = 'Flora24 active=' . ($active ? 'true' : 'false');
    if (($item['type'] ?? '') === 'service') {
        return [$active ? 'instock' : 'outofstock', $detail . ' | ' . $item['type']];
    }
    $id = mflowers_flora24_normalize_id($item['id']);
    $recipe = ($item['type'] ?? '') === 'recipe';
    if ($recipe) {
        $detail .= ' | recipe | showOnWebsite=' . (isset($item['showOnWebsite']) ? ($item['showOnWebsite'] ? 'true' : 'false') : '?');
    }
    if (($stocks[$id] ?? null) === false || (!array_key_exists($id, $stocks) && isset($stocks['__missing_id']))) {
        $reason = array_key_exists($id, $stocks) ? 'некоректні дані залишків' : 'є записи без productId';
        return [false, $detail . ' | /v1/stock: ' . $reason];
    }
    if ($active && array_key_exists($id, $stocks) && $stocks[$id] === null) {
        return [null, $detail . ' | /v1/stock: немає підтвердженого qty'];
    }
    $qty = $stocks[$id] ?? 0;
    $label = $recipe ? "доступно" : "qty";
    $detail .= isset($stocks[$id]) ? " | {$label}={$qty}" : ' | запису залишків немає';
    if ($recipe && $active && !isset($stocks[$id])) return [null, $detail];
    return [$active && $qty > 0 ? 'instock' : 'outofstock', $detail];
}

function mflowers_flora24_sync_data($api_key, $cron = false, $flora_id = '', $batch = '', &$info = []) {
    $info = [];
    if (!$cron && $batch === '' && $flora_id !== '') {
        $id = mflowers_flora24_normalize_id($flora_id);
        $stocks = mflowers_flora24_catalog($api_key, false, true, '', strtoupper($id));
        if (is_wp_error($stocks)) return $stocks;
        $catalog = mflowers_flora24_catalog($api_key, false, false, '', $flora_id, $info['products']);
        if (is_wp_error($catalog)) {
            if ($catalog->get_error_code() === 'flora_search') {
                $summary = isset($stocks[$id]) ? 'qty=' . $stocks[$id] : 'немає даних про залишок';
                return new WP_Error('flora_search', "/v1/stock: $summary. " . $catalog->get_error_message());
            }
            return $catalog;
        }
        return [$catalog, $stocks];
    }
    $catalog = mflowers_flora24_catalog($api_key, $cron, false, $batch, '', $info['products']);
    if (is_wp_error($catalog)) return $catalog;
    $stocks = mflowers_flora24_catalog($api_key, $cron, true, $batch, '', $info['stock']);
    if (is_wp_error($stocks)) return $stocks;
    return [$catalog, $stocks];
}

add_action('wp_ajax_mflowers_flora24_check_stock', 'mflowers_flora24_check_stock');
function mflowers_flora24_check_stock() {
    check_ajax_referer('mflowers_flora24_dashboard_action', '_ajax_nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'No access'], 403);
    $pid = (int) ($_POST['product_id'] ?? 0);
    $id = $pid ? mflowers_flora24_normalize_id(get_post_meta($pid, '_flora24_id', true)) : '';
    $key = get_option('mflowers_flora24_api_key', '');
    if (!$key || !preg_match('/^prd-[a-z0-9-]+$/D', $id)) {
        wp_send_json_error(['message' => 'Перевірте API-ключ та ID Flora24.']);
    }
    $stocks = mflowers_flora24_catalog($key, false, true, '', strtoupper($id));
    if (is_wp_error($stocks)) wp_send_json_error(['message' => $stocks->get_error_message()]);
    if (isset($stocks[$id])) {
        $message = "Залишок для синхронізації: {$stocks[$id]}";
    } else {
        $message = array_key_exists($id, $stocks) ? 'немає підтвердженого qty' : 'запису товару в items немає';
        $message .= '. Кількість невідома';
    }
    wp_send_json_success(['message' => '/v1/stock ' . strtoupper($id) . ' | ' . $message . '. Товар не змінено.']);
}

add_action('wp_ajax_mflowers_flora24_execute_single_sync', 'mflowers_flora24_execute_single_sync_handler');
function mflowers_flora24_execute_single_sync_handler() {
    check_ajax_referer('mflowers_flora24_dashboard_action', '_ajax_nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'No access'], 403);

    $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    $flora_id   = isset($_POST['flora_id']) ? sanitize_text_field($_POST['flora_id']) : '';

    if (!$product_id || empty($flora_id)) {
        wp_send_json_error(['message' => 'Невірні параметри']);
    }

    $api_key = get_option('mflowers_flora24_api_key', '');
    if (empty($api_key)) wp_send_json_error(['message' => 'Відсутній API-ключ']);

    $product = wc_get_product($product_id);
    $p_name  = $product ? $product->get_name() : "ID {$product_id}";

    // --- MUTEX / LOCK MECHANISM ---
    if (get_transient('mflowers_flora24_sync_lock')) {
        wp_send_json_error(['message' => 'Процес синхронізації вже виконується у фоні. Зачекайте хвилину.']);
    }
    set_transient('mflowers_flora24_sync_lock', '1', 5 * MINUTE_IN_SECONDS);

    $batch = $_POST['stock_batch'] ?? '';
    if (!is_string($batch) || !preg_match('/^[a-z0-9]{1,40}$/D', $batch)) $batch = '';
    $flora_map = mflowers_flora24_sync_data($api_key, false, $flora_id, $batch, $info);
    $meta = ['cache' => $info, 'server_time' => time()];
    if (is_wp_error($flora_map)) {
        delete_transient('mflowers_flora24_sync_lock');
        $message = $flora_map->get_error_message();
        if ($flora_map->get_error_code() !== 'flora_search') mflowers_flora24_write_log_file("Помилка API для [{$p_name}]: {$message}");
        wp_send_json_error($meta + [
            'message' => $message,
            'status_code' => $flora_map->get_error_code(),
            'retry_after' => (int) $flora_map->get_error_data(),
            'stop_batch' => true,
        ]);
    }
    list($flora_map, $stocks) = $flora_map;
    $found_flora = $flora_map[mflowers_flora24_normalize_id($flora_id)] ?? null;

    if ($found_flora === null) {
        update_post_meta($product_id, '_flora24_sync_status', 'not_found');
        delete_transient('mflowers_flora24_sync_lock');
        mflowers_flora24_write_log_file("Помилка: Товар ID {$product_id} (Flora ID: {$flora_id}) [{$p_name}] не знайдено в CRM");
        wp_send_json_error($meta + ['message' => 'Товар не знайдено в CRM', 'status_code' => 'not_found']);
    }

    if (!$product) {
        delete_transient('mflowers_flora24_sync_lock');
        wp_send_json_error($meta + ['message' => 'Товар видалено з сайту']);
    }

    // Strict Object structure checks validation routine
    if (!isset($found_flora['price'])) {
        delete_transient('mflowers_flora24_sync_lock');
        mflowers_flora24_write_log_file("Помилка валідації товару [{$p_name}]: Відсутнє поле price в об'єкті CRM");
        wp_send_json_error($meta + ['message' => 'Відсутнє обов\'язкове поле ціни в CRM об\'єкті.']);
    }

    $old_price = $product->get_regular_price();
    $old_stock = $product->get_stock_status();
    $old_stock_text = ($old_stock === 'instock') ? 'В наявності' : 'Немає';

    $new_price = floatval($found_flora['price']) / 100;
    list($new_stock_status, $detail) = mflowers_flora24_availability($found_flora, $stocks);
    if ($new_stock_status === false) {
        delete_transient('mflowers_flora24_sync_lock');
        $message = "Товар пропущено без змін. {$detail}";
        mflowers_flora24_write_log_file("ID {$product_id}: {$message}");
        wp_send_json_error($meta + ['message' => $message, 'status_code' => 'stock_invalid']);
    }
    if ($new_stock_status === null) {
        $manual_absent = $batch === '' && ($_POST['manual_absent'] ?? '') === '1';
        $unknown_absent = ($_POST['unknown_absent'] ?? '') === '1'
            && in_array($found_flora['type'] ?? '', ['recipe', 'composition'], true);
        if (($manual_absent || $unknown_absent) &&
            current_user_can('edit_post', $product_id) &&
            mflowers_flora24_normalize_id(get_post_meta($product_id, '_flora24_id', true)) === mflowers_flora24_normalize_id($flora_id)) {
            $new_stock_status = 'outofstock';
            $detail .= $unknown_absent ? ' | Немає (невідома наявність, за вибором користувача)' : ' | Немає (вручну)';
        } else {
            $product->set_regular_price($new_price);
            $product->save();
            update_post_meta($product_id, '_flora24_sync_status', 'unknown_stock');
            delete_transient('mflowers_flora24_sync_lock');
            $message = "Ціна: {$new_price} грн. Наявність залишено без змін. {$detail}";
            mflowers_flora24_write_log_file("ID {$product_id}: {$message}");
            wp_send_json_error($meta + ['message' => $message, 'status_code' => 'unknown_stock', 'price' => $new_price]);
        }
    }
    $is_active = $new_stock_status === 'instock';
    $new_stock_text = $is_active ? 'В наявності' : 'Немає';
    $stock_html = $is_active ? '<span style="color:#46b450;">В наявності</span>' : '<span style="color:#dc3232;">Немає</span>';

    $product->set_regular_price($new_price);
    $product->set_stock_status($new_stock_status);
    $product->save();
    if ($product->get_stock_status() !== $new_stock_status) {
        delete_transient('mflowers_flora24_sync_lock');
        $message = "WooCommerce не підтвердив наявність ({$detail}). Перевірте керування запасами.";
        mflowers_flora24_write_log_file("ID {$product_id}: {$message}");
        wp_send_json_error($meta + ['message' => $message]);
    }

    update_post_meta($product_id, '_flora24_sync_status', 'synced');

    $log_changes = "Ціна: [{$old_price} грн -> {$new_price} грн] | Наявність: [{$old_stock_text} -> {$new_stock_text}] | {$detail}";
    mflowers_flora24_write_log_file("Товар ID {$product_id} (Flora ID: {$flora_id}) [{$p_name}]: {$log_changes}");

    // Release Lock
    delete_transient('mflowers_flora24_sync_lock');

    wp_send_json_success($meta + [
        'price'       => $new_price,
        'in_stock'    => $is_active,
        'stock_html'  => $stock_html,
        'log_changes' => $log_changes,
        'title'       => $p_name
    ]);
}

// =========================================================================
// 5. FILE SYSTEM STORAGE LOGGER
// =========================================================================

function mflowers_flora24_write_log_file($message) {
    $upload_dir = wp_upload_dir();
    $log_dir    = path_join($upload_dir['basedir'], 'flora24-logs');
    
    if (!file_exists($log_dir)) wp_mkdir_p($log_dir);

    // Garbage collector routine (30 days lifespan ceiling limit constraint execution loop)
    $files = glob($log_dir . '/sync-*.log');
    $thirty_days_ago = time() - (30 * DAY_IN_SECONDS);
    foreach ($files as $file) {
        if (is_file($file) && filemtime($file) < $thirty_days_ago) {
            @unlink($file);
        }
    }

    $current_date = date('Y-m-d');
    $log_file     = path_join($log_dir, "sync-{$current_date}.log");
    $time         = date('H:i:s');
    
    $log_entry = "[{$time}] {$message}\n";
    @file_put_contents($log_file, $log_entry, FILE_APPEND);
}

function mflowers_flora24_get_log_files() {
    $upload_dir = wp_upload_dir();
    $log_dir    = path_join($upload_dir['basedir'], 'flora24-logs');
    if (!file_exists($log_dir)) return [];

    $files = glob($log_dir . '/sync-*.log');
    if (empty($files)) return [];

    usort($files, function($a, $b) {
        return filemtime($b) - filemtime($a);
    });

    return array_map('basename', $files);
}

// =========================================================================
// 6. ACTION SCHEDULER BACKGROUND AGENT (AUTOMATED CRON SYNC)
// =========================================================================

add_action('init', function() {
    if (!class_exists('ActionScheduler')) return;

    $cron_enable   = get_option('mflowers_flora24_cron_enable', 'no');
    $cron_interval = intval(get_option('mflowers_flora24_cron_interval', HOUR_IN_SECONDS));

    if ($cron_enable === 'yes') {
        if (!as_next_scheduled_action('mflowers_flora24_cron_sync_event')) {
            as_schedule_recurring_action(time(), $cron_interval, 'mflowers_flora24_cron_sync_event'); 
        }
    } else {
        as_unschedule_all_actions('mflowers_flora24_cron_sync_event');
    }
});

add_action('mflowers_flora24_cron_sync_event', 'mflowers_flora24_execute_cron_sync');
function mflowers_flora24_execute_cron_sync() {
    // Prevent overlapping during automation tasks
    if (get_transient('mflowers_flora24_sync_lock')) {
        mflowers_flora24_write_log_file("Авто-Крон | Пропущено: Інший процес синхронізації активний.");
        return;
    }
    set_transient('mflowers_flora24_sync_lock', '1', 10 * MINUTE_IN_SECONDS);

    $api_key = get_option('mflowers_flora24_api_key', '');
    if (empty($api_key)) {
        delete_transient('mflowers_flora24_sync_lock');
        return;
    }

    $products_query = new WP_Query([
        'post_type'      => 'product',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'meta_query'     => [
            ['key' => '_flora24_id', 'compare' => 'EXISTS'],
            ['key' => '_flora24_id', 'value' => '', 'compare' => '!=']
        ]
    ]);

    if (empty($products_query->posts)) {
        delete_transient('mflowers_flora24_sync_lock');
        return;
    }

    $flora_map = mflowers_flora24_sync_data($api_key, true);
    if (is_wp_error($flora_map)) {
        delete_transient('mflowers_flora24_sync_lock');
        mflowers_flora24_write_log_file("Авто-Крон | Помилка API: " . $flora_map->get_error_message());
        return;
    }

    list($flora_map, $stocks) = $flora_map;
    foreach ($products_query->posts as $pid) {
        $flora_id = trim(get_post_meta($pid, '_flora24_id', true));
        $norm_site_id = mflowers_flora24_normalize_id($flora_id);
        
        $product = wc_get_product($pid);
        $p_name  = $product ? $product->get_name() : "ID {$pid}";

        if (isset($flora_map[$norm_site_id])) {
            if ($product) {
                $p_data = $flora_map[$norm_site_id];
                
                if (!isset($p_data['price'])) continue;

                $old_price = $product->get_regular_price();
                $old_stock = $product->get_stock_status() === 'instock' ? 'В наявності' : 'Немає';
                
                $new_price = floatval($p_data['price']) / 100;
                list($status, $detail) = mflowers_flora24_availability($p_data, $stocks);
                if ($status === false) {
                    mflowers_flora24_write_log_file("Авто-Крон | ID {$pid}: пропущено без змін. {$detail}");
                    continue;
                }
                if ($status === null) {
                    if ($old_price != $new_price) {
                        $product->set_regular_price($new_price);
                        $product->save();
                    }
                    update_post_meta($pid, '_flora24_sync_status', 'unknown_stock');
                    mflowers_flora24_write_log_file("Авто-Крон | ID {$pid}: Ціна {$new_price} грн. Наявність залишено без змін. {$detail}");
                    continue;
                }
                $new_stock = $status === 'instock' ? 'В наявності' : 'Немає';

                if ($old_price != $new_price || $product->get_stock_status() !== $status) {
                    $product->set_regular_price($new_price);
                    $product->set_stock_status($status);
                    $product->save();
                    if ($product->get_stock_status() !== $status) {
                        mflowers_flora24_write_log_file("Авто-Крон | ID {$pid}: WooCommerce не підтвердив наявність ({$detail}). Перевірте керування запасами.");
                        continue;
                    }

                    mflowers_flora24_write_log_file("Авто-Крон | Товар ID {$pid} (Flora ID: {$flora_id}) [{$p_name}]: Ціна [{$old_price} -> {$new_price}] | Наявність [{$old_stock} -> {$new_stock}] | {$detail}");
                }
                update_post_meta($pid, '_flora24_sync_status', 'synced');
            }
        } else {
            update_post_meta($pid, '_flora24_sync_status', 'not_found');
            mflowers_flora24_write_log_file("Авто-Крон | Помилка: Товар ID {$pid} (Flora ID: {$flora_id}) [{$p_name}] не знайдено в CRM");
        }
    }

    delete_transient('mflowers_flora24_sync_lock');
}