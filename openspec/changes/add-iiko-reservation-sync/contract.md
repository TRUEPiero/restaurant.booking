# iikoCloud — границы проверенного контракта

14.12.2026. Базовый коммит 55f254f. До добавления iiko команда `node tests/run.js` прошла 12 проверок из 12. Схема 14. Следующую миграцию сверить с lib/schema.php перед выпуском. В HANDLERS зарегистрирован только Битрикс24. Новому обработчику нужны фактический зал и собственная ревизия маршрута в SYNC_ROUTES. Использовать AvailabilityLocks до изменения мест, сетевые вызовы выполнять после освобождения. Срок хранения IntegrationJournal составляет 90 дней.

Сверено 15.12.2026 с [OpenAPI iiko](https://api.iiko.help/docs/en/api-reference/swagger.json) и [руководством](https://api.iiko.help/docs/en/guides/table-reservations/). POST https://api-ru.iiko.services/api/1/reserve/, Bearer из /api/v2/access_token. Группа лимитов не гарантирует выдачу прав ключу. Для каждой операции нужны доступ ключа к организации и лицензия на резервы. Ответы ниже — синтетические выдержки, не результаты обращения к кассе.

| Метод | Направление и поля | Версия, состояние и группа ограничений | Пример |
|---|---|---|---|
| available_organizations | Чтение, опционально organizationIds, includeDisabled, returnAdditionalInfo, returnExternalData | 7.1.5 Orders preparing | `{"organizations":[{"id":"o"}]}` |
| available_terminal_groups | Чтение organizationIds | 7.1.5 Orders preparing, спящие группы отдельно | `{"terminalGroups":[{"organizationId":"o","items":[]}]}` |
| available_restaurant_sections | Чтение terminalGroupIds, опционально returnSchema и revision | 7.1.5 Orders preparing | `{"restaurantSections":[{"id":"s","terminalGroupId":"g","tables":[]}]}` |
| restaurant_sections_workload | Чтение restaurantSectionIds, dateFrom, опционально dateTo | 7.1.5 Data dictionaries. Без контактов и статуса | `{"reserves":[{"id":"r","tableIds":["t"],"durationInMinutes":60,"estimatedStartTime":"2026-12-16 12:00:00.000","guestsCount":2}]}` |
| create | Запись organizationId, customer, phone, durationInMinutes, shouldRemind, tableIds, estimatedStartTime. Дополнительно id, terminalGroupId, guestsCount, comment, externalNumber, transportToFrontTimeout, guests, eventType, createReserveSettings | 7.1.5 Orders creating. Будущее местное время кассы, международный телефон, уникальный UUID | `{"correlationId":"c","reserveInfo":{"id":"r"}}` |
| status_by_id | Чтение organizationId, reserveIds, опционально sourceKeys | 7.1.5 Orders receiving. Допустимо для проверки собственных команд | `{"reserves":[{"id":"r","organizationId":"o","isDeleted":false}]}` |
| cancel | Запись organizationId, reserveId, cancelReason | 8.2.6 Order status changing. Только New после подтверждения кассы. ClientNotAppeared, ClientRefused или Other | `{"correlationId":"c"}` |
| change_tables | Запись organizationId, reserveId, tableIds | 9.0.5 Orders changing, связанный резерв | `{"correlationId":"c"}` |
| change_estimated_start_time | Запись organizationId, reserveId, newEstimatedStartTime | 9.0.5 Orders changing, связанный резерв | `{"correlationId":"c"}` |

Для команд запись correlationId не означает успешного выполнения. Проверять /api/1/commands/status по organizationId и correlationId, затем status_by_id. При неизвестном результате повторное создание исключено. 401 обновляет токен один раз, 402 ограничивает доступ конкретной организации, 429 требует паузы. Методы add_items, change_items, add_payments и поле order относятся к банкетам и заказам вне объёма изменения. В группе reserve нет самостоятельных методов изменения длительности, контактов, комментария, числа гостей, явки, завершения и закрытия стола.

Проверка фактических прав, статусов, событий и корреляции при таймауте остаётся в 1.3.
