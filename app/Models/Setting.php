<?php

namespace App\Models;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

// System configuration: one row per key in `settings`. Like the other models it is a set
// of static query builder methods. A key that was never saved falls back to DEFAULTS, so
// the app works before anyone opens the configuration page.
class Setting
{
    protected const TABLE = 'settings';

    // Every row lives in the cache under this key (see all()).
    protected const CACHE_KEY = 'settings.all';

    // The keys the app knows, with the value used until one is saved.
    public const SESSION_START_TIME = 'ready_to_eat_meal_session.default_start_time';

    public const SESSION_END_TIME = 'ready_to_eat_meal_session.default_end_time';

    // Where the snack cart stands: one fixed place, printed on the menu, orders and notifications.
    public const SNACK_CART_LOCATION = 'snack_cart.location';

    // The users who receive a copy of EVERY notification (a JSON list of user ids).
    public const NOTIFICATION_WATCHERS = 'notifications.watchers';

    // The users told when a dish is requested (a JSON list of user ids). Not the same list as the
    // watchers: these people only handle dish requests.
    public const DISH_REQUEST_WATCHERS = 'notifications.dish_request_watchers';

    // '1' = the dish request alert is also emailed / sent as a Google Chat message. Their own switches,
    // apart from the ones above (those are for the order notifications): '0' = in-app only.
    public const DISH_REQUEST_EMAIL = 'notifications.dish_request_email';

    public const DISH_REQUEST_GOOGLE_CHAT = 'notifications.dish_request_google_chat';

    // '1' = every notification is also sent by email; '0' = in-app only.
    public const EMAIL_NOTIFICATIONS = 'notifications.email_enabled';

    // '1' = every notification is also sent as a Google Chat direct message; '0' = not.
    public const GOOGLE_CHAT_NOTIFICATIONS = 'notifications.google_chat_enabled';

    // '1' = a customer may cancel their own pending order from My Orders; '0' = only staff can.
    public const CUSTOMER_CANCEL = 'orders.customer_cancel';

    // The fewest and the most plates ONE pre-order may hold. The maximum is empty
    // when there is no limit.
    public const PRE_ORDER_MIN_QUANTITY = 'pre_orders.min_quantity';

    public const PRE_ORDER_MAX_QUANTITY = 'pre_orders.max_quantity';

    // Where customers are offered a discount: off | orders (the live menu) | pre_orders | both.
    public const DISCOUNT_MODE = 'discounts.mode';

    public const DISCOUNT_MODES = ['off', 'orders', 'pre_orders', 'both'];

    // Ala carte (a plate without rice): where customers may order it - off | orders | pre_orders | both -
    // and how much a plate costs less without its rice (pesos, per plate).
    public const ALA_CARTE_MODE = 'ala_carte.mode';

    public const ALA_CARTE_RICE_PRICE = 'ala_carte.rice_price';

    public const ALA_CARTE_MODES = ['off', 'orders', 'pre_orders', 'both'];

    // The name shown on every page, the title bar and the emails, and the path (on the public
    // disk) of the uploaded logo. An empty logo = the built-in Cucina mark.
    public const APP_NAME = 'app.name';

    public const APP_LOGO = 'app.logo';

    // What the name is until an admin changes it: the name of the product, not .env's APP_NAME
    // (which is Laravel's "Laravel" on a fresh install).
    public const DEFAULT_APP_NAME = 'Cucina';

    // The colour theme (a key of config/themes.php), read through the Theme class in App\Support.
    public const THEME_ACCENT = 'theme.accent';

    // The two public legal pages, written by an admin in Markdown: the privacy policy (GET /privacy-policy)
    // and the terms of service of ordering (GET /terms-of-service). Each has its text (empty = the built-in
    // text in resources/legal/<page>.md) and an optional address people can write to.
    public const PRIVACY_POLICY_CONTENT = 'privacy_policy.content';

    public const PRIVACY_POLICY_CONTACT_EMAIL = 'privacy_policy.contact_email';

    public const TERMS_OF_SERVICE_CONTENT = 'terms_of_service.content';

    public const TERMS_OF_SERVICE_CONTACT_EMAIL = 'terms_of_service.contact_email';

    // page => the settings behind it.
    public const LEGAL_PAGES = [
        'privacy-policy' => ['content' => self::PRIVACY_POLICY_CONTENT, 'email' => self::PRIVACY_POLICY_CONTACT_EMAIL],
        'terms-of-service' => ['content' => self::TERMS_OF_SERVICE_CONTENT, 'email' => self::TERMS_OF_SERVICE_CONTACT_EMAIL],
    ];

    // The public support page (GET /support): a Markdown help text (empty = the built-in one in
    // resources/support/default.md) and the ways to reach whoever runs the place. All optional.
    public const SUPPORT_CONTENT = 'support.content';

    public const SUPPORT_EMAIL = 'support.email';

    public const SUPPORT_PHONE = 'support.phone';

    public const SUPPORT_HOURS = 'support.hours';

    // The longest page text. The value column is TEXT (65,535 BYTES) and a character can take
    // four, so 15,000 characters always fit.
    public const LEGAL_MAX_LENGTH = 15000;

    public const DEFAULTS = [
        self::SUPPORT_CONTENT => '',
        self::SUPPORT_EMAIL => '',
        self::SUPPORT_PHONE => '',
        self::SUPPORT_HOURS => '',
        self::PRIVACY_POLICY_CONTENT => '',
        self::PRIVACY_POLICY_CONTACT_EMAIL => '',
        self::TERMS_OF_SERVICE_CONTENT => '',
        self::TERMS_OF_SERVICE_CONTACT_EMAIL => '',
        self::APP_NAME => self::DEFAULT_APP_NAME,
        self::APP_LOGO => '',
        // The original ink look until an admin picks a colour (an unknown value also reads as this).
        self::THEME_ACCENT => 'ink',
        self::SESSION_START_TIME => '09:00',
        self::SESSION_END_TIME => '17:00',
        self::SNACK_CART_LOCATION => '',
        self::NOTIFICATION_WATCHERS => '[]',
        self::DISH_REQUEST_WATCHERS => '[]',
        self::DISH_REQUEST_EMAIL => '0',
        self::DISH_REQUEST_GOOGLE_CHAT => '0',
        // Off until an admin turns it on: mail has to be set up in .env first.
        self::EMAIL_NOTIFICATIONS => '0',
        // Off until an admin turns it on: the Chat app's key has to be set up in .env first.
        self::GOOGLE_CHAT_NOTIFICATIONS => '0',
        // Off until an admin allows it: until now only staff cancelled an order.
        self::CUSTOMER_CANCEL => '0',
        self::PRE_ORDER_MIN_QUANTITY => '10',
        self::PRE_ORDER_MAX_QUANTITY => '',
        // Off until an admin turns it on: nobody is offered a discount by surprise.
        self::DISCOUNT_MODE => 'off',
        // Off until an admin turns it on: staff must first mark which dishes come with rice.
        self::ALA_CARTE_MODE => 'off',
        self::ALA_CARTE_RICE_PRICE => '0',
    ];

    /* -------- Reads -------- */

    // One setting: the saved value, else the key's default (null for an unknown key).
    public static function get(string $key): ?string
    {
        $value = self::all()[$key]['value'] ?? null;

        return $value ?? (self::DEFAULTS[$key] ?? null);
    }

    // Every saved row as [key => ['value', 'updated_at']] from ONE query, then kept in the cache.
    // The table is small and read on every request (name, logo, switches); with a database on
    // another machine each query is a network trip. set() forgets it (after commit) on every change.
    protected static function all(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => DB::table(self::TABLE)
            ->get(['key', 'value', 'updated_at'])
            ->mapWithKeys(fn (object $row) => [$row->key => ['value' => $row->value, 'updated_at' => $row->updated_at]])
            ->all());
    }

    // The app's name and logo: ['name' => string, 'logo' => ?path, 'logo_url' => ?url].
    //
    // It is read on EVERY page (layouts, welcome, error pages, emails), so:
    //  - the two keys come in ONE query, remembered for the rest of the web request (not in the
    //    console: a queue worker lives for hours and must see a change; the tests count as web),
    //    and every set() forgets it, so a save is never read back stale;
    //  - it can never fail: an error page asks too, and a database that is down must not turn a
    //    500 into a second error, so any problem reads as the defaults;
    //  - a logo whose file is gone (uploads not copied to a new server) reads as "no logo" instead
    //    of a broken picture.
    public static function brand(): array
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        if ($request && $request->attributes->has('brand')) {
            return $request->attributes->get('brand');
        }

        $brand = ['name' => self::DEFAULT_APP_NAME, 'logo' => null, 'logo_url' => null];

        try {
            $name = trim((string) (self::all()[self::APP_NAME]['value'] ?? ''));
            $logo = trim((string) (self::all()[self::APP_LOGO]['value'] ?? ''));

            if ($name !== '') {
                $brand['name'] = $name;
            }

            if ($logo !== '' && Storage::disk('public')->exists($logo)) {
                $brand['logo'] = $logo;
                $brand['logo_url'] = Storage::disk('public')->url($logo);
            }
        } catch (Throwable $error) {
            // The defaults above stand.
        }

        $request?->attributes->set('brand', $brand);

        return $brand;
    }

    public static function appName(): string
    {
        return self::brand()['name'];
    }

    // The URL of the uploaded logo, or null when the built-in mark is used.
    public static function appLogoUrl(): ?string
    {
        return self::brand()['logo_url'];
    }

    // The default window of a new Ready-To-Eat Meal Session, as H:i strings.
    public static function sessionWindow(): array
    {
        return [
            'start_time' => self::get(self::SESSION_START_TIME),
            'end_time' => self::get(self::SESSION_END_TIME),
        ];
    }

    // Where the snack cart stands ('' = not set).
    public static function snackCartLocation(): string
    {
        return (string) self::get(self::SNACK_CART_LOCATION);
    }

    // Is the email copy of notifications switched on?
    public static function emailNotifications(): bool
    {
        return self::get(self::EMAIL_NOTIFICATIONS) === '1';
    }

    // Is the Google Chat copy of notifications switched on?
    public static function googleChatNotifications(): bool
    {
        return self::get(self::GOOGLE_CHAT_NOTIFICATIONS) === '1';
    }

    // May a customer cancel their own pending order? Read fresh on every cancel, so switching it
    // off stops the very next request.
    public static function customerCancel(): bool
    {
        return self::get(self::CUSTOMER_CANCEL) === '1';
    }

    // The discount switch: one of DISCOUNT_MODES. A damaged value reads as "off".
    public static function discountMode(): string
    {
        $mode = (string) self::get(self::DISCOUNT_MODE);

        return in_array($mode, self::DISCOUNT_MODES, true) ? $mode : 'off';
    }

    // Are discounts offered for this kind of order? $kind: 'orders' (the live menu) or
    // 'pre_orders'. Read fresh on every checkout, so switching it off stops the very next order.
    public static function discountsFor(string $kind): bool
    {
        $mode = self::discountMode();

        return $mode === 'both' || $mode === $kind;
    }

    // The ala carte switch: one of ALA_CARTE_MODES. A damaged value reads as "off".
    public static function alaCarteMode(): string
    {
        $mode = (string) self::get(self::ALA_CARTE_MODE);

        return in_array($mode, self::ALA_CARTE_MODES, true) ? $mode : 'off';
    }

    // How much one plate costs less without its rice, in pesos with cents. A damaged or negative
    // value reads as 0.
    public static function ricePrice(): float
    {
        return max(0.0, round((float) self::get(self::ALA_CARTE_RICE_PRICE), 2));
    }

    // Can customers order a plate without rice for this kind of order? $kind: 'orders' or
    // 'pre_orders'. It needs the switch AND a rice price above 0 (a deduction of nothing is not an
    // offer). Read fresh on every checkout, so switching it off stops the very next order.
    public static function alaCarteFor(string $kind): bool
    {
        $mode = self::alaCarteMode();

        return ($mode === 'both' || $mode === $kind) && self::ricePrice() > 0;
    }

    // The plates one pre-order may hold: ['min' => int >= 1, 'max' => ?int]. A max of
    // null means "no limit". A damaged value reads as the default, and a maximum below
    // the minimum is ignored, so an order is never impossible to place.
    public static function preOrderLimits(): array
    {
        $min = (int) self::get(self::PRE_ORDER_MIN_QUANTITY);
        $min = $min >= 1 ? $min : (int) self::DEFAULTS[self::PRE_ORDER_MIN_QUANTITY];

        $max = (int) self::get(self::PRE_ORDER_MAX_QUANTITY);
        $max = $max >= $min ? $max : null;

        return ['min' => $min, 'max' => $max];
    }

    // The built-in text of a legal page (Markdown, with {app_name}); '' if the file cannot be read.
    public static function defaultLegalContent(string $page): string
    {
        $text = @file_get_contents(resource_path('legal/' . $page . '.md'));

        return $text === false ? '' : str_replace("\r\n", "\n", trim($text));
    }

    // A legal page as the public page and the configuration form need it ($page: a key of LEGAL_PAGES):
    //   content       the Markdown to show (what was saved, else the built-in text)
    //   custom        true when an admin saved their own text
    //   contact_email the address to write to, or '' for none
    //   updated_at    when the text or the address last changed (null while nothing was saved)
    public static function legalPage(string $page): array
    {
        $keys = self::LEGAL_PAGES[$page];

        $saved = trim((string) self::get($keys['content']));
        $email = trim((string) self::get($keys['email']));

        $rows = collect(array_values($keys))->map(fn (string $key) => self::all()[$key]['updated_at'] ?? null)->filter();

        return [
            'content' => $saved !== '' ? $saved : self::defaultLegalContent($page),
            'custom' => $saved !== '',
            'contact_email' => $email,
            'updated_at' => $rows->isEmpty() ? null : Carbon::parse($rows->max()),
        ];
    }
    // The built-in help text of the support page (Markdown, with {app_name}); '' if unreadable.
    public static function defaultSupportContent(): string
    {
        $text = @file_get_contents(resource_path('support/default.md'));

        return $text === false ? '' : str_replace("\r\n", "\n", trim($text));
    }

    // The support page as the public page and the configuration form need it:
    //   content   the Markdown to show (what was saved, else the built-in text)
    //   custom    true when an admin saved their own text
    //   email, phone, hours   how to reach the shop ('' = not given)
    public static function support(): array
    {
        $saved = trim((string) self::get(self::SUPPORT_CONTENT));

        return [
            'content' => $saved !== '' ? $saved : self::defaultSupportContent(),
            'custom' => $saved !== '',
            'email' => trim((string) self::get(self::SUPPORT_EMAIL)),
            'phone' => trim((string) self::get(self::SUPPORT_PHONE)),
            'hours' => trim((string) self::get(self::SUPPORT_HOURS)),
        ];
    }

    // The ids of the users who receive every notification, as ints. A damaged
    // value reads as "nobody" rather than breaking an order.
    public static function notificationWatchers(): array
    {
        return self::userIdList(self::NOTIFICATION_WATCHERS);
    }

    // The ids of the users told about every dish request, as ints (a damaged value reads as "nobody").
    public static function dishRequestWatchers(): array
    {
        return self::userIdList(self::DISH_REQUEST_WATCHERS);
    }

    // Is the dish request alert also emailed? (Independent of the switch for order notifications.)
    public static function dishRequestEmail(): bool
    {
        return self::get(self::DISH_REQUEST_EMAIL) === '1';
    }

    // Is the dish request alert also sent as a Google Chat message? (Independent of the other switch.)
    public static function dishRequestGoogleChat(): bool
    {
        return self::get(self::DISH_REQUEST_GOOGLE_CHAT) === '1';
    }

    // A setting that holds a JSON list of user ids.
    protected static function userIdList(string $key): array
    {
        $ids = json_decode((string) self::get($key), true);

        return is_array($ids)
            ? array_values(array_unique(array_filter(array_map('intval', $ids))))
            : [];
    }

    /* -------- Writes -------- */

    // Save the app name (the caller has trimmed and validated it).
    public static function setAppName(string $name): void
    {
        self::set(self::APP_NAME, $name);
    }

    // Save the logo's path on the public disk; null goes back to the built-in mark.
    public static function setAppLogo(?string $path): void
    {
        self::set(self::APP_LOGO, $path ?? '');
    }

    // Switch the email copy of notifications on or off.
    public static function setEmailNotifications(bool $enabled): void
    {
        self::set(self::EMAIL_NOTIFICATIONS, $enabled ? '1' : '0');
    }

    // Switch the Google Chat copy of notifications on or off.
    public static function setGoogleChatNotifications(bool $enabled): void
    {
        self::set(self::GOOGLE_CHAT_NOTIFICATIONS, $enabled ? '1' : '0');
    }

    // Save the colour theme (the caller has validated it against config/themes.php).
    public static function setThemeAccent(string $slug): void
    {
        self::set(self::THEME_ACCENT, $slug);
    }

    // Allow or forbid customers to cancel their own pending order.
    public static function setCustomerCancel(bool $allowed): void
    {
        self::set(self::CUSTOMER_CANCEL, $allowed ? '1' : '0');
    }

    // Save where discounts are offered (the caller has validated it against DISCOUNT_MODES).
    public static function setDiscountMode(string $mode): void
    {
        self::set(self::DISCOUNT_MODE, $mode);
    }

    // Save where ala carte is offered and the rice price (the caller has validated both).
    public static function setAlaCarte(string $mode, float $ricePrice): void
    {
        DB::transaction(function () use ($mode, $ricePrice) {
            self::set(self::ALA_CARTE_MODE, $mode);
            self::set(self::ALA_CARTE_RICE_PRICE, number_format($ricePrice, 2, '.', ''));
        });
    }

    // Save the pre-order limits (a null maximum = no limit).
    public static function setPreOrderLimits(int $min, ?int $max): void
    {
        DB::transaction(function () use ($min, $max) {
            self::set(self::PRE_ORDER_MIN_QUANTITY, (string) $min);
            self::set(self::PRE_ORDER_MAX_QUANTITY, $max === null ? '' : (string) $max);
        });
    }

    // Save a legal page (the caller has validated both). Only a value that really changed is
    // written, so "last updated" moves when the page does and not on every save of the form. The
    // text equal to the built-in one, or empty, is stored as '' (= keep following the built-in
    // text). A null argument leaves that value alone.
    public static function setLegalPage(string $page, ?string $content, ?string $contactEmail): void
    {
        $keys = self::LEGAL_PAGES[$page];
        $values = [];

        if ($content !== null) {
            $content = trim(str_replace("\r\n", "\n", $content));
            $values[$keys['content']] = $content === self::defaultLegalContent($page) ? '' : $content;
        }

        if ($contactEmail !== null) {
            $values[$keys['email']] = trim($contactEmail);
        }

        DB::transaction(function () use ($values) {
            foreach ($values as $key => $value) {
                if ((string) self::get($key) !== $value) {
                    self::set($key, $value);
                }
            }
        });
    }
    // Save the support page (the caller has validated everything). As for the legal pages, text equal
    // to the built-in one is stored as '' (= keep following it) and only a changed value is written.
    // A null argument leaves that value alone.
    public static function setSupport(?string $content, ?string $email, ?string $phone, ?string $hours): void
    {
        $values = [];

        if ($content !== null) {
            $content = trim(str_replace("\r\n", "\n", $content));
            $values[self::SUPPORT_CONTENT] = $content === self::defaultSupportContent() ? '' : $content;
        }

        foreach ([self::SUPPORT_EMAIL => $email, self::SUPPORT_PHONE => $phone, self::SUPPORT_HOURS => $hours] as $key => $value) {
            if ($value !== null) {
                $values[$key] = trim($value);
            }
        }

        DB::transaction(function () use ($values) {
            foreach ($values as $key => $value) {
                if ((string) self::get($key) !== $value) {
                    self::set($key, $value);
                }
            }
        });
    }

    // Save who receives every notification.
    public static function setNotificationWatchers(array $userIds): void
    {
        self::set(self::NOTIFICATION_WATCHERS, json_encode(array_values(array_unique(array_filter(array_map('intval', $userIds))))));
    }

    // Save who is told about every dish request.
    public static function setDishRequestWatchers(array $userIds): void
    {
        self::set(self::DISH_REQUEST_WATCHERS, json_encode(array_values(array_unique(array_filter(array_map('intval', $userIds))))));
    }

    // Switch the email / Google Chat copy of the dish request alert on or off.
    public static function setDishRequestChannels(?bool $email, ?bool $googleChat): void
    {
        if ($email !== null) {
            self::set(self::DISH_REQUEST_EMAIL, $email ? '1' : '0');
        }

        if ($googleChat !== null) {
            self::set(self::DISH_REQUEST_GOOGLE_CHAT, $googleChat ? '1' : '0');
        }
    }

    // Save one setting (insert, or replace the value of the existing key).
    public static function set(string $key, ?string $value): void
    {
        // The name / logo remembered for this request (see brand()) may be the one just replaced.
        request()->attributes->remove('brand');

        $now = now();

        // Not updateOrInsert: it would rewrite created_at on every save.
        $changed = DB::table(self::TABLE)->where('key', $key)->update(['value' => $value, 'updated_at' => $now]);

        if ($changed === 0 && ! DB::table(self::TABLE)->where('key', $key)->exists()) {
            DB::table(self::TABLE)->insert(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Forget the cached rows once the write is visible to others (inside a transaction: at its
        // commit), or a request in between could cache the old value for good.
        DB::afterCommit(fn () => Cache::forget(self::CACHE_KEY));
    }

    // Save the default Ready-To-Eat Meal Session window.
    public static function setSessionWindow(string $start, string $end): void
    {
        DB::transaction(function () use ($start, $end) {
            self::set(self::SESSION_START_TIME, $start);
            self::set(self::SESSION_END_TIME, $end);
        });
    }
}
