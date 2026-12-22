# Обязательные проверки

| ID | Что должно быть верно | Чем проверить |
|---|---|---|
| `editor_save_revision` | сохранение без правок не меняет текст, ревизия восстанавливается | сценарий `wordpress-article-editor` на стенде |
| `rendered_content` | текст, ссылки, подписи, карты, колоды и вставки показаны, нет сырых шорткодов | предпросмотр гостем и `wordpress-shortcode-roundtrip` для вложенных тегов |
| `media_s3` | обложка и картинки открываются, размер и тип верные, есть подпись там, где она нужна | GET с заголовком Chrome из `wordpress-media-integrity` |
| `seo_hosts` | заголовок, описание, canonical на `.ru`, `.com` закрыт от поиска | `audit_seo_hosts.py` из `wordpress-seo-editorial` |
| `mobile_accessibility` | 320 px и компьютер, порядок заголовков, клавиатура, нет прокрутки вбок | `page_shots.mjs` из `wordpress-shared-tool-ui`, `audit_accessibility_html.py` |
| `ads_analytics` | текущий баннер, один счётчик, на стенде счётчиков нет | `audit_ads_analytics.py` из `wordpress-ads-analytics` |
| `cache_delivery` | после обновления гость видит новую версию на узлах | `wordpress-runtime-stack`; для новой записи после публикации |
| `rollback` | известна ревизия или прежний статус и SHA кода | номер ревизии в WordPress |

Для отложенной публикации дополнительно: часовой пояс сайта, ожидаемое время UTC и сам переход на стенде.

Проверка неприменима — `not_applicable` с причиной. Удалять строку из файла нельзя.
