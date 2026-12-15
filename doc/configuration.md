[← Managing roles](managing-roles.md) · [Docs index](README.md) · [Extending →](extending.md)

# Configuration reference

Everything lives under the `odiseo_sylius_rbac` extension. Nothing here is required: the plugin
ships its own declarations and boots with them.

```yaml
# config/packages/odiseo_sylius_rbac_plugin.yaml
odiseo_sylius_rbac:
    # your overrides
```

Your configuration is **merged by key** with what the plugin prepends, so redefining one route
leaves the rest untouched.

See what the resulting configuration looks like at any time:

```bash
bin/console debug:config odiseo_sylius_rbac
```

## The keys

| Key | Type | Default | What it is for |
|---|---|---|---|
| [`route_permissions`](#route_permissions) | map | the routes Sylius leaves uncovered | Say which permission a route requires |
| [`declared_permissions`](#declared_permissions) | map | empty | Declare standalone permissions without a route |
| [`excluded_routes`](#excluded_routes) | list | login, logout, password reset, dashboard | Routes that deliberately require nothing |
| [`deny_unprotected_admin_routes`](#deny_unprotected_admin_routes) | bool | `true` | Deny anything no permission covers |
| [`hookable_permissions`](#hookable_permissions) | map | Sylius' buttons and widgets | Hide a button or widget behind a permission |
| [`ungated_action_hookables`](#ungated_action_hookables) | map | form and navigation controls | Buttons that deliberately carry no permission |
| [`live_component_permissions`](#live_component_permissions) | map | Sylius' admin components | Which permission a live component checks |
| [`live_component_action_permissions`](#live_component_action_permissions) | map | empty | Which permission specific live component actions check |
| [`live_component_excluded`](#live_component_excluded) | list | the channel selector | Components that deliberately require nothing |
| [`entity_autocomplete_permissions`](#entity_autocomplete_permissions) | map | four Sylius aliases | Which permission an autocomplete alias checks |
| [`subject_parents`](#subject_parents) | map | five Sylius subjects | Nest a subject under another in the tree |
| [`folded_api_subjects`](#folded_api_subjects) | map | 29 API-only subjects | Fold an API-only resource into its parent |
| [`sylius_sections`](#legacy-keys) | map | the pre-v3 sections | Read only by the migration command |
| [`custom_sections`](#legacy-keys) | map | `rbac` | Read only by the migration command |

---

## `route_permissions`

Maps an admin route to the permission it requires, and optionally gives that permission a label
and a group in the tree.

```yaml
odiseo_sylius_rbac:
    route_permissions:
        app_admin_supplier_index:
            permission: app.supplier.index
            label: app.ui.permission.supplier_index   # translation key, optional
            group: catalog                            # tree heading, optional
```

| Field | Required | Notes |
|---|---|---|
| `permission` | yes | `{package}.{subject}.{operation}` |
| `label` | no | Translation key shown in the tree; a machine-made name is used otherwise |
| `group` | no | Which tree heading to file it under; presentation only |

Use it for two kinds of routes Sylius doesn't cover on its own: routes that enforce nothing at
all, and routes that declare `permission: true` but whose controller can't be mapped to a resource
action, so nothing ever checks it.

You can also use it to **override** what a resource route asks for. Declarations always win over
discovery, on both the HTML admin and the API.

> [!NOTE]
> These declarations are loaded by the plugin itself, not by your `config.yaml` imports: they are
> the only thing standing between an administrator and endpoints like impersonation, so they
> cannot be optional. Your own entries still override any of them by key.

<details>
<summary>What the plugin ships</summary>

Around 35 entries covering impersonation, the taxon index redirect, avatar removal, confirmation
email resends, invokable delete controllers, the order history screen, statistics, and the API
endpoints whose operation cannot be derived from the URI. Read them, with the reasoning for each,
in [`config/app/route_permissions.yaml`](../config/app/route_permissions.yaml).

</details>

## `declared_permissions`

Declares standalone permissions that do not belong to a route — for example permissions used by
[`live_component_permissions`](#live_component_permissions),
[`live_component_action_permissions`](#live_component_action_permissions),
[`hookable_permissions`](#hookable_permissions), or custom authorization checks — keyed by
permission identifier.

```yaml
odiseo_sylius_rbac:
    declared_permissions:
        app.widget.archive:
            label: app.ui.permission.widget_archive   # translation key, optional
            group: catalog                            # tree heading, optional
        app.widget.export: ~                          # optional metadata may be omitted
```

| Field | Required | Notes |
|---|---|---|
| key | yes | `{package}.{subject}.{operation}` |
| `label` | no | Translation key shown in the tree; a machine-made name is used otherwise |
| `group` | no | Which tree heading to file it under; presentation only |

When a `declared_permissions` entry uses the same identifier as a route-discovered permission or a
`route_permissions` entry, the registry merges them in order (route discovery, then
`route_permissions`, then `declared_permissions`): any non-null `label` or `group` in
`declared_permissions` overrides the route metadata, while omitted (`null`) fields preserve the
existing route metadata.

Each standalone entry keeps its permission registered even when a route with the same permission
is removed. Use `route_permissions` to attach metadata whose lifetime follows a route.

## `excluded_routes`

Admin routes that deliberately require no permission.

```yaml
odiseo_sylius_rbac:
    excluded_routes:
        - app_admin_health_check
```

Defaults: `sylius_admin_login`, `sylius_admin_login_check`, `sylius_admin_logout`, the four
password-reset routes, the API's password reset and authentication token endpoints, and
`sylius_admin_dashboard`.

The dashboard is left open on purpose. If a role is missing one widget's permission, you land on
the dashboard after logging in instead of hitting a 403, since the widgets are gated one by one.

> [!WARNING]
> This list is for permissions that deliberately do not exist, not for skipping one that does.
> The plugin's own suite fails if an entry names a route the resource controller already checks.

## `deny_unprotected_admin_routes`

```yaml
odiseo_sylius_rbac:
    deny_unprotected_admin_routes: true   # default
```

When it's on, an admin route with no matching permission gets denied. That's the whole point of
the plugin: a route nobody protected shouldn't be reachable.

Only turn it off while migrating an application with a lot of uncovered routes, and use
[`odiseo:rbac:debug --strict`](console.md#the-coverage-check) to work through the list before
turning it back on.

## `hookable_permissions`

Hides a button, an action or a dashboard widget behind a permission, by hook and hookable name.

```yaml
odiseo_sylius_rbac:
    hookable_permissions:
        'sylius_admin.product.index.content.grid.actions':
            export: app.product.export

        # A list grants on *any* of them -- for a dropdown that would
        # otherwise open onto nothing once every item inside it is denied.
        'sylius_admin.order.show.content.header.title_block.actions':
            list: ['sylius.order.cancel', 'sylius.order.resend_confirmation_email']
```

This doesn't create a hookable, it just adds a permission to one Sylius (or another plugin) has
already registered. An entry naming a hookable the installed version doesn't ship just gets
skipped, which is why hooks that only exist from Sylius 2.1 on can sit right next to the rest.

Gate the button itself, not a whole table cell. Hiding a `<td>` drops a cell and shifts the row
out of line with its header.

<details>
<summary>What the plugin ships</summary>

The dashboard widgets, the order screen's transitions and Actions dropdown, the product and
variant action buttons, promotion and catalog promotion buttons, taxon and customer screen
buttons. See [`config/app/hookable_permissions.yaml`](../config/app/hookable_permissions.yaml).

</details>

## `ungated_action_hookables`

Hookables under an `*.actions*` hook that deliberately carry no permission: form controls
(`update`, `cancel`), navigation (`list`, `show`, `view_in_store`), and rows that are not buttons
despite the hook name.

```yaml
odiseo_sylius_rbac:
    ungated_action_hookables:
        'app_admin.supplier.update.content.header.title_block.actions': ['cancel', 'update']
```

The runtime ignores this key. It only exists so a coverage test can tell a deliberate decision
apart from something you just forgot, so a new button Sylius ships breaks the build instead of
sitting there inviting a 403.

## `live_component_permissions`

Live components mapped to the permission their own screen already checks.

```yaml
odiseo_sylius_rbac:
    live_component_permissions:
        'app_admin:supplier:form': app.supplier.update
```

`sylius_admin_live_component` is one route shared by every live component, so a single declared
permission wouldn't make sense for all of them. Hence one entry per component.

<details>
<summary>What the plugin ships</summary>

Every Sylius admin component: the dashboard widgets mapped to the resource each one summarises
(`count_shipments_to_ship` → `sylius.shipment.index`), every `:form` component mapped to its
resource's `update`, the coupon generator, the shipment ship form, and the components of the
Mollie and PayPal plugins bundled with `sylius-standard`.

</details>

## `live_component_action_permissions`

Maps individual actions of a live component to the permission each action requires, keyed by
component name and exact, case-sensitive Live action name.

```yaml
odiseo_sylius_rbac:
    live_component_action_permissions:
        'app_admin:supplier:panel':
            get: app.supplier.index
            archive: app.supplier.update
            delete: app.supplier.delete
```

Use `get` for the default Live action (re-rendering the component). Configuration merges by
component and action key while preserving exact key names. Each component map must contain at
least one action with a non-empty string permission identifier; empty component maps and the
reserved `_batch` action key are rejected.

Resolution order for a covered component:

1. Exact action match in `live_component_action_permissions`
2. Built-in `sylius_admin:taxon:tree` rule (`get` → `sylius.taxon.index`, other actions → `sylius.taxon.update`)
3. Component-wide fallback in `live_component_permissions`
4. Denied when nothing matches — an action-only component with no `live_component_permissions`
   entry denies any action not listed here

`live_component_permissions` retains Symfony's existing key normalization, which can turn dashes
into underscores. For component names containing dashes, declare each action in the exact-key map
above to avoid relying on a normalized fallback key.

`live_component_excluded` always takes precedence: a component listed there skips permission
checks even if it also appears in `live_component_action_permissions` or
`live_component_permissions`.

An action's response can include the re-rendered component. That request checks the invoked
action's permission. A request to the default Live action checks the `get` permission.

For `_batch` requests on covered components, every individual action permission in the batch is
checked on the main request before the controller runs. Invalid, empty, or missing batch actions,
as well as reserved action names `get` and `_batch` inside a batch, are denied.

## `live_component_excluded`

The live-component counterpart to `excluded_routes`.

```yaml
odiseo_sylius_rbac:
    live_component_excluded:
        - 'sylius_admin:dashboard:channel_selector'   # default
```

The channel selector only changes which channel the *other* widgets filter by. It doesn't expose
or change anything on its own.

## `entity_autocomplete_permissions`

`sylius_admin_entity_autocomplete` is one route shared by every autocomplete field. Aliases that
always query one fixed entity get the permission that entity's own index screen checks.

```yaml
odiseo_sylius_rbac:
    entity_autocomplete_permissions:
        sylius_admin_taxon: sylius.taxon.index            # defaults
        sylius_admin_product: sylius.product.index
        sylius_admin_product_variant: sylius.product_variant.index
        sylius_admin_product_attribute: sylius.product_attribute.index
```

Grid filter aliases aren't listed here on purpose. They're reused across every grid, so their
target travels with the request and gets resolved from that instead.

## `subject_parents`

Nests a subject under another one in the tree, for the cases where the identifier doesn't say
where it belongs, or gets it wrong.

```yaml
odiseo_sylius_rbac:
    subject_parents:
        sylius.shop_user: sylius.customer                       # defaults
        sylius.product_taxon: sylius.taxon
        sylius.channel_pricing_log_entry: sylius.product_variant
        sylius.impersonation: sylius.customer
        sylius.address: sylius.customer
```

This is presentation only, it never touches a stored pattern. A subject whose identifier already
extends its parent, like `sylius.promotion_coupon` under `sylius.promotion`, gets nested without
needing an entry here.

You need the defaults because the identifier comes from the controller's service name, not from
where you actually reach the screen. "Manage product positions" is `sylius.product_taxon`, but you
get to it from the *taxon* screen. "Price history" is `sylius.channel_pricing_log_entry`, but it
lives on the *variant* screen.

## `folded_api_subjects`

Resources the API exposes but the admin has no screen for: images, translations, provinces,
promotion rules. Their operations resolve to the parent's `update` or `show` instead of getting
permissions of their own.

```yaml
odiseo_sylius_rbac:
    folded_api_subjects:
        app.supplier_translation: app.supplier
```

The rule we followed for the defaults: if you edit it as part of the parent's form (a row in a
collection, a translation in the locale accordion) and nobody would grant it separately, it's not
really its own subject. Folding it in keeps it out of the registry and the tree, so the tree shows
screens instead of database tables.

<details>
<summary>What the plugin ships</summary>

29 entries: product images, associations and translations; taxon images and translations; variant
translations and channel pricings; attribute, option and association-type translations and values;
provinces; promotion rules, actions and translations; catalog promotion actions, scopes and
translations; shipping and payment method rules, translations and gateway config; avatar images;
order items, units, adjustments and address log entries.

</details>

## Legacy keys

`sylius_sections` and `custom_sections` are the pre-v3 section map: a section name and the admin
route prefixes it covered.

```yaml
odiseo_sylius_rbac:
    custom_sections:
        suppliers:
            - app_admin_supplier
```

They're still accepted so an application upgrading from 2.x can boot with its old configuration
in place, and so a role holding a custom section can be translated into the routes that section
actually covered. **Nothing at runtime reads them.** Only
[`odiseo:rbac:migrate-permissions`](console.md#migrating-from-2x) does.

The plugin ships the pre-v3 map — the five Sylius sections and its own `rbac` — from
`config/app/legacy_sections.yaml`, which it loads itself. Yours merge with it: a section of your
own is added, and prefixes you list under a section that's already there join the ones already
in it. Nothing you declare takes away a section you didn't mention, which is what would leave a
role holding it with nothing after the migration.

A custom section over routes the resource controller doesn't handle — invokable controllers,
custom actions — is translated through your [`route_permissions`](#route_permissions)
declarations. Without them the section covers no permission the migration can grant, and the
command reports it.

They'll be removed in 4.0. See [Upgrading to 3.0](../UPGRADE-3.0.md).

---

[← Managing roles](managing-roles.md) · [Docs index](README.md) · [Extending →](extending.md)
