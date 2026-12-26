<?php
/**
 * Регистрация настроек, справка, объявление и блоки страницы колоды.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Settings {
    public function register_help_settings() {
        register_setting('hs_decks_help_settings', 'hs_decks_help_text');
    }

    public function register_plugin_settings() {
        register_setting('hs_decks_plugin_settings', 'hs_decks_per_page', array(
            'type' => 'integer',
            'default' => self::DEFAULT_PER_PAGE,
            'sanitize_callback' => 'absint'
        ));
    }

    public function register_announcement_settings() {
        register_setting('hs_decks_announcement_settings', 'hs_decks_announcement_text', array(
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'wp_kses_post'
        ));
        register_setting('hs_decks_announcement_settings', 'hs_decks_announcement_image', array(
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'esc_url_raw'
        ));
        register_setting('hs_decks_announcement_settings', 'hs_decks_announcement_button_text', array(
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'sanitize_text_field'
        ));
        register_setting('hs_decks_announcement_settings', 'hs_decks_announcement_button_url', array(
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'esc_url_raw'
        ));
    }

    public function register_layout_settings() {
        register_setting('hs_decks_layout_settings', 'hs_decks_single_top_content', array(
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'wp_kses_post'
        ));
        register_setting('hs_decks_layout_settings', 'hs_decks_single_bottom_content', array(
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => 'wp_kses_post'
        ));
    }

    public function render_help_page() {
        if (!current_user_can(Unified_HS_Capabilities::CAP_MANAGE_SETTINGS)) {
            wp_die(esc_html__('Недостаточно прав', 'unified-hs-plugins'));
        }

        // Показываем уведомление об успешном сбросе
        if (isset($_GET['flushed']) && $_GET['flushed'] == '1') {
            echo '<div class="notice notice-success is-dismissible"><p>Правила постоянных ссылок успешно обновлены!</p></div>';
        }
        ?>
        <div class="wrap">
            <h1>Настройки помощи для колод</h1>
            <form method="post" action="options.php">
                <?php settings_fields('hs_decks_help_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="hs_decks_help_text">Текст помощи</label>
                        </th>
                        <td>
                            <?php
                            $help_text = get_option('hs_decks_help_text', 'Используйте фильтры для поиска колод по классу, режиму или тегам. Нажмите на кнопку "Скопировать код" чтобы получить код колоды для игры.');
                            wp_editor($help_text, 'hs_decks_help_text', array(
                                'textarea_rows' => 10,
                                'media_buttons' => false,
                            ));
                            ?>
                            <p class="description">Этот текст будет отображаться при наведении на значок "?" в правом верхнем углу блока с колодами</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Сохранить настройки'); ?>
            </form>

            <hr style="margin: 30px 0;">

            <h2>Исправление постоянных ссылок</h2>
            <p>Если ссылки на колоды не работают (ошибка 404), нажмите кнопку ниже для обновления правил постоянных ссылок:</p>
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <?php wp_nonce_field('hs_decks_flush_rewrite_rules'); ?>
                <input type="hidden" name="action" value="hs_decks_flush_rewrite_rules">
                <?php submit_button('Обновить правила постоянных ссылок', 'secondary'); ?>
            </form>
            <p class="description">Также можно зайти в <a href="<?php echo admin_url('options-permalink.php'); ?>">Настройки → Постоянные ссылки</a> и просто нажать "Сохранить изменения"</p>

            <hr style="margin: 40px 0;">

            <h2>Настройки отображения</h2>
            <form method="post" action="options.php">
                <?php settings_fields('hs_decks_plugin_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="hs_decks_per_page">Колод на странице</label>
                        </th>
                        <td>
                            <input type="number" id="hs_decks_per_page" name="hs_decks_per_page"
                                   value="<?php echo esc_attr(get_option('hs_decks_per_page', self::DEFAULT_PER_PAGE)); ?>"
                                   min="1" max="100" step="1" style="width: 100px;">
                            <p class="description">Количество колод, отображаемых на одной странице (по умолчанию: 13)</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Сохранить настройки'); ?>
            </form>
        </div>
        <?php
    }

    public function render_about_page() {
        if (!current_user_can(Unified_HS_Capabilities::CAP_VIEW_SHORTCODES)) {
            wp_die(esc_html__('Недостаточно прав', 'unified-hs-plugins'));
        }

        ?>
        <div class="wrap">
            <h1>О плагине Hearthstone Decks Manager</h1>

            <div style="background: #fff; padding: 20px; border-left: 4px solid #2271b1; margin: 20px 0;">
                <h2>Шорткод ленты</h2>
                <p><strong>Базовая лента с фильтрами (включая объявления и кнопку помощи):</strong></p>
                <input type="text" value="[hs_decks]" readonly onclick="this.select()"
                       style="width: 100%; padding: 10px; font-family: monospace; background: #f0f0f0; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; margin-bottom: 10px;">

                <p><strong>Фиксированное количество карточек (с пагинацией):</strong></p>
                <input type="text" value='[hs_decks deck="6"]' readonly onclick="this.select()"
                       style="width: 100%; padding: 10px; font-family: monospace; background: #f0f0f0; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; margin-bottom: 10px;">

                <p><strong>Гибкая витрина из случайных колод за 2 дня (независимый шорткод):</strong></p>
                <input type="text" value='[hs_decks_random count="2"]' readonly onclick="this.select()"
                       style="width: 100%; padding: 10px; font-family: monospace; background: #f0f0f0; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; margin-bottom: 10px;">

                <p class="description">
                    <strong>deck</strong> — задаёт число карточек на странице с пагинацией.<br>
                    <strong>hs_decks_random</strong> — отдельный шорткод, выводящий указанное количество случайных колод за последние 48 часов. Учитывает атрибуты <code>class</code> и <code>time</code> по аналогии с основной лентой.
                </p>
            </div>

            <div style="background: #fff; padding: 20px; border-left: 4px solid #72aee6; margin: 20px 0;">
                <h2>Группы и одиночные колоды</h2>
                <p><strong>Группа:</strong></p>
                <input type="text" value='[hs_deck_group ids="1,2,3,4" columns="2"]' readonly onclick="this.select()"
                       style="width: 100%; padding: 10px; font-family: monospace; background: #f0f0f0; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; margin-bottom: 10px;">
                <p class="description">IDs перечисляйте через запятую, параметр <code>columns</code> управляет числом карточек в ряд.</p>

                <p><strong>Одна колода:</strong></p>
                <input type="text" value='[hs_deck id="123"]' readonly onclick="this.select()"
                       style="width: 100%; padding: 10px; font-family: monospace; background: #f0f0f0; border: 1px solid #ddd; border-radius: 4px; font-size: 14px;">
                <p class="description">ID можно скопировать прямо в редакторе колоды (вверху страницы).</p>
            </div>

            <div style="background: #fff; padding: 20px; border-left: 4px solid #d4af37; margin: 20px 0;">
                <h2>Гибкость ленты</h2>
                <ul style="line-height: 1.8; margin-left: 18px;">
                    <li><strong>Шорткоды внутри ленты:</strong> в карточке отметьте «Шорткод вместо карточки» — произвольный контент появится в `[hs_decks]`, но не затронет одиночные страницы.</li>
                    <li><strong>Глобальные блоки перед/после колод:</strong> страница «Конфигурация» добавляет рекламные шорткоды над и под каждой карточкой и на страницах записей.</li>
                    <li><strong>Глобальное объявление:</strong> страница «Объявление» позволяет вывести единый баннер (текст + изображение) во всех шорткодах.</li>
                    <li><strong>Исключение из случайных подборок:</strong> опция «Исключить из случайных» оставляет колоду только в основной ленте `[hs_decks]`.</li>
                    <li><strong>Отображение во всех классах/режимах:</strong> опция расширяет участие колоды во всех фильтрах.</li>
                    <li><strong>Автоматический код колоды:</strong> в одиночном посте колоды всегда выводятся карточка, кнопки и блок с кодом.</li>
                </ul>
            </div>

            <div style="background: #fff; padding: 20px; border-left: 4px solid #00a32a; margin: 20px 0;">
                <h2>Админ-инструменты</h2>
                <ul style="line-height: 1.8; margin-left: 18px;">
                    <li><strong>«Помощь»</strong> — текст тултипа для пользователей ленты.</li>
                    <li><strong>«Конфигурация»</strong> — глобальные блоки перед/после колод.</li>
                    <li><strong>«Объявление»</strong> — единый баннер, который отображается во всех шорткодах.</li>
                    <li><strong>«Теги»</strong> — просмотр и массовое удаление тегов из всех колод.</li>
                    <li><strong>Метабоксы колоды:</strong> настройка доказательства легенды, скрытия из ленты, замены карточки шорткодом, принудительного показа во всех классах/режимах и исключения из случайных подборок.</li>
                </ul>
            </div>

            <div style="background: #fff; padding: 20px; border-left: 4px solid #d63638; margin: 20px 0;">
                <h2>Памятка по созданию колоды</h2>
                <ol style="line-height: 2;">
                    <li>Создайте запись «Колода HS», добавьте миниатюру и код колоды.</li>
                    <li>Заполните стоимость пыли, теги, класс и режим.</li>
                    <li>Загрузите доказательство легенды (если нужно) и отметьте, где показывать кнопку.</li>
                    <li>Используйте дополнительные опции: скрыть из ленты, заменить карточку шорткодом, показать во всех классах, исключить из случайных подборок.</li>
                    <li>Сохраните — вверху появится шорткод вида `[hs_deck id="123"]`.</li>
                </ol>
            </div>

            <div style="background: #f0f6fc; padding: 20px; border-radius: 4px; margin: 20px 0;">
                <h2>Ключевые возможности</h2>
                <ul style="line-height: 1.8; margin-left: 18px;">
                    <li>✅ Фильтры по классу (включая «все классы»), режиму, тегам, дате, стоимости.</li>
                    <li>✅ Поиск по названию и тегам. Сортировка по дате, числу игр, винрейту, копированиям и стоимости.</li>
                    <li>✅ Пагинация «Загрузить ещё», мобильная адаптация.</li>
                    <li>✅ Автоматическое отслеживание копирований кода.</li>
                    <li>✅ Глобальные объявления и блоки для рекламы/служебного текста.</li>
                    <li>✅ Отдельный шорткод случайных подборок с учётом исключений.</li>
                    <li>✅ Возможность заменять карточку произвольным шорткодом.</li>
                    <li>✅ Страница тегов для массового удаления и чистки ленты.</li>
                </ul>
            </div>
        </div>
        <?php
    }

    public function render_announcement_page() {
        if (!current_user_can(Unified_HS_Capabilities::CAP_MANAGE_ANNOUNCEMENTS)) {
            wp_die(esc_html__('Недостаточно прав', 'unified-hs-plugins'));
        }

        wp_enqueue_media();
        $announcement_text = get_option('hs_decks_announcement_text', '');
        $announcement_image = get_option('hs_decks_announcement_image', '');
        $announcement_btn_text = get_option('hs_decks_announcement_button_text', '');
        $announcement_btn_url = get_option('hs_decks_announcement_button_url', '');
        ?>
        <div class="wrap">
            <h1>Глобальное объявление</h1>
            <p>Этот блок отображается во всех лентах и шорткодах плагина. Оставьте поля пустыми, чтобы скрыть объявление.</p>
            <form method="post" action="options.php">
                <?php settings_fields('hs_decks_announcement_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="hs_decks_announcement_text">Текст объявления</label></th>
                        <td>
                            <textarea id="hs_decks_announcement_text" name="hs_decks_announcement_text" rows="6" style="width:100%;"><?php echo esc_textarea($announcement_text); ?></textarea>
                            <p class="description">Можно использовать базовый HTML для ссылок и выделений.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="hs_decks_announcement_image">Изображение</label></th>
                        <td>
                            <div style="margin-bottom:10px;">
                                <input type="text" id="hs_decks_announcement_image" name="hs_decks_announcement_image" value="<?php echo esc_attr($announcement_image); ?>" style="width:60%; max-width:400px;">
                                <button type="button" class="button" id="hs-decks-upload-announcement-image">Загрузить/выбрать</button>
                            </div>
                            <?php if ($announcement_image): ?>
                                <img src="<?php echo esc_url($announcement_image); ?>" alt="" style="max-width:300px; display:block; border:1px solid #ccc; border-radius:6px;">
                            <?php endif; ?>
                            <p class="description">Опционально. Показывается слева от текста (при ширине более 500px).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="hs_decks_announcement_button_text">Текст кнопки</label></th>
                        <td>
                            <input type="text" id="hs_decks_announcement_button_text" name="hs_decks_announcement_button_text" value="<?php echo esc_attr($announcement_btn_text); ?>" style="width:300px;">
                            <p class="description">Если оставить пустым, кнопка не будет показываться.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="hs_decks_announcement_button_url">Ссылка кнопки</label></th>
                        <td>
                            <input type="url" id="hs_decks_announcement_button_url" name="hs_decks_announcement_button_url" value="<?php echo esc_attr($announcement_btn_url); ?>" style="width:100%;">
                            <p class="description">Укажите полный URL. Кнопка откроется в новой вкладке.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Сохранить объявление'); ?>
            </form>
        </div>
        <script>
        jQuery(document).ready(function($){
            var file_frame;
            $('#hs-decks-upload-announcement-image').on('click', function(e){
                e.preventDefault();
                if (file_frame) {
                    file_frame.open();
                    return;
                }
                file_frame = wp.media.frames.file_frame = wp.media({
                    title: 'Выберите изображение объявления',
                    button: { text: 'Использовать' },
                    multiple: false
                });
                file_frame.on('select', function(){
                    var attachment = file_frame.state().get('selection').first().toJSON();
                    $('#hs_decks_announcement_image').val(attachment.url);
                });
                file_frame.open();
            });
        });
        </script>
        <?php
    }

    public function render_layout_settings_page() {
        if (!current_user_can(Unified_HS_Capabilities::CAP_MANAGE_LAYOUT)) {
            wp_die(esc_html__('Недостаточно прав', 'unified-hs-plugins'));
        }

        $top_content = get_option('hs_decks_single_top_content', '');
        $bottom_content = get_option('hs_decks_single_bottom_content', '');
        ?>
        <div class="wrap">
            <h1>Конфигурация страниц колод</h1>
            <p>Используйте эти поля, чтобы добавить рекламные шорткоды, текст или HTML в каждую страницу колоды. Содержимое будет автоматически добавлено до и после блока колоды.</p>
            <form method="post" action="options.php">
                <?php settings_fields('hs_decks_layout_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="hs_decks_single_top_content">Контент перед колодой</label></th>
                        <td>
                            <textarea id="hs_decks_single_top_content" name="hs_decks_single_top_content" rows="6" style="width:100%;"><?php echo esc_textarea($top_content); ?></textarea>
                            <p class="description">Можно использовать любой текст, HTML или шорткоды. Отображается перед блоком колоды на всех страницах.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="hs_decks_single_bottom_content">Контент после колоды</label></th>
                        <td>
                            <textarea id="hs_decks_single_bottom_content" name="hs_decks_single_bottom_content" rows="6" style="width:100%;"><?php echo esc_textarea($bottom_content); ?></textarea>
                            <p class="description">Появляется сразу после блока колоды и кода. Подходит для ссылок, подписок и пр.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Сохранить конфигурацию'); ?>
            </form>
        </div>
        <?php
    }
}
