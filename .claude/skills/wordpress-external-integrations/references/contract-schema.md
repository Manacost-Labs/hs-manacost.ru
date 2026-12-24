# Описание обмена в `config/integrations`

Берите за образец `config/integrations/koloda-hearthstone.json`. Обязательные поля:

| Поле | Что писать |
|---|---|
| `name`, `owner`, `purpose` | имя, кто отвечает, зачем это сайту |
| `direction` | `inbound`, `outbound` или `bidirectional` |
| `endpoints` | список адресов или объект «имя: адрес» без ключей |
| `authentication` | способ и имя переменной, без значения |
| `data_classes` | публичные данные, служебные, личные |
| `timeout_seconds` | положительное число |
| `retry` | `max_attempts` от 1, когда повторяем, пауза |
| `idempotency` | ключ повтора или почему он не нужен |
| `rate_limit` | предел и действие при 429 |
| `observability` | где видно успех и ошибку |
| `degradation` | что видит читатель при сбое |
| `disable_switch` | чем выключить |

Проверка ищет и похожие на ключ значения, но гарантий не даёт: просмотрите файл глазами.
