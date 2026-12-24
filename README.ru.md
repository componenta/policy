# Componenta Policy

[English](README.md) · [Руководство по использованию](docs/usage.ru.md)

Библиотека авторизации для PHP-приложений. Позволяет описывать правила доступа на основе ролей, разрешений, владения ресурсами, иерархии ролей и пользовательских политик, а также проверять их через единую точку входа.

## Установка

```bash
composer require componenta/policy
```

Документация описывает **разрабатываемую ветку 4.x**, для которой требуются PHP 8.5.13+, Componenta Config 4, DI 6 и Identity 1.1. Приведённая команда устанавливает доступную стабильную версию. Для установки зависимостей и проверки исходников используйте [инструкцию по интеграции](docs/development.md).

## Быстрый старт

Политику можно проверить непосредственно, без создания контейнера зависимостей:

```php
use Componenta\Policy\Actor\PermissionAwareInterface;
use Componenta\Policy\Context\Context;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Permission\PermissionCollectionInterface;
use Componenta\Policy\Permission\PermissionInterface;
use Componenta\Policy\Policies\PermissionPolicy;

enum PostPermission: string implements PermissionInterface
{
    case EDIT = 'posts.edit';

    public function getName(): string
    {
        return $this->value;
    }
}

final readonly class User implements PermissionAwareInterface
{
    public function __construct(
        public PermissionCollectionInterface $permissions,
    ) {}
}

$user = new User(new PermissionCollection([PostPermission::EDIT]));
$policy = new PermissionPolicy(PostPermission::EDIT);

$result = $policy->enforce($user, new Context()); // true
```

Политика возвращает `true`, если доступ разрешён, или `DenyReason`, если доступ запрещён. Некорректные входные данные и ошибки вычисления приводят к исключениям, а не к решениям о доступе.

Для проверки доступа в приложении зарегистрируйте политики по идентификаторам действий или объявите их с помощью PHP-атрибутов, затем используйте `PolicyEnforcer`.

| Метод | Результат |
|---|---|
| `can($actionId, $actor, $context = [])` | `bool` |
| `check($actionId, $actor, $context = [])` | `true\|AccessDenied` |
| `enforce($actionId, $actor, $context = [])` | Завершение при разрешении; `AccessDeniedException` при отказе |

По умолчанию доступ к действию без политики запрещён. Все три метода распространяют ошибки вычисления.

## Встроенные политики

| Политика | Условие доступа |
|---|---|
| `RolePolicy` | Есть хотя бы одна из указанных ролей |
| `PermissionPolicy` | Есть все или хотя бы одно из требуемых разрешений |
| `OwnerPolicy` | Субъект владеет ресурсом из контекста |
| `HierarchyPolicy` | Одна роль субъекта строго превосходит каждую роль цели |
| `CallbackPolicy` | Выполняется правило, заданное замыканием |
| `AllOf`, `OneOf` | Выполняются все правила или хотя бы одно из них |
| `Allow`, `Deny` | Явное разрешение или запрет |

В библиотеку входят коллекции ролей и разрешений, стратегии сравнения ролей по рангу, графу и пользовательскому замыканию, а также поставщики политик, которые находят и объединяют правила из зарегистрированных наборов и атрибутов.

### Политики с замыканиями

Передайте замыкание в `new CallbackPolicy($callback)` или укажите `#[CallbackPolicy(Rules::decide(...))]` на классе или методе. При каждом разрешении атрибута создаётся политика. При каждой проверке замыкание получает текущего субъекта и `ContextInterface`. Политика не внедряет сервисы и не кеширует решения.

Для разрешения доступа верните `true`, для отказа — `DenyReason`. Любой другой результат, включая `false`, вызывает `CallbackPolicyException`. Исключения с интерфейсом `PolicyExceptionInterface` распространяются без изменений. Остальные ошибки и исключения оборачиваются в `CallbackPolicyException`. Исходная ошибка доступна через `getPrevious()`.

## Интеграция

Зарегистрируйте `Componenta\Policy\ConfigProvider` в конфигурации приложения. Он регистрирует службу проверки доступа, стандартный поставщик политик, фабрику контекста и поставщик анонимного субъекта.

Используя перечисление разрешений и импорт политики из предыдущего примера, объявите правило с помощью атрибута:

```php
#[PermissionPolicy(PostPermission::EDIT)]
final class EditPost {}
```

После настройки службы по [примеру интеграции](docs/usage.ru.md#конфигурация-и-внедрение-зависимостей) вызов `$enforcer->can(EditPost::class, $user)` проверит это разрешение. Политики класса и метода разрешаются отдельно: при поиске политики метода правила класса автоматически не добавляются.

## Документация

- [Руководство по использованию](docs/usage.ru.md) — субъекты, политики, иерархия, контекст, поставщики политик, конфигурация, ошибки и переход на новую версию.
- [Инструкция для разработчиков](docs/development.md) — версии зависимостей, тесты, покрытие, мутационное тестирование и измерение производительности.

Приложение отвечает за аутентификацию и передаёт доверенный объект субъекта и контекст. Библиотека принимает решение о доступе, но не аутентифицирует пользователей и не формирует HTTP-ответы.

## Лицензия

[MIT](LICENSE)
