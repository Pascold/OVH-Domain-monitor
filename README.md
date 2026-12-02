# 🌐 OVH Domain Monitor

A lightweight PHP tool that checks the **OVHcloud API** to see whether your favourite domains are free to register.
Keep the domain list in `config.env` and see the status and pricing on a clean `index.php` dashboard.

![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)
![OVHcloud](https://img.shields.io/badge/API-OVHcloud-123F6D?logo=ovh&logoColor=white)
![Zero dependencies](https://img.shields.io/badge/dependencies-0-success)
![License: MIT](https://img.shields.io/badge/license-MIT-blue)

![OVH Domain Monitor dashboard](docs/screenshot.png)

---

## ✨ Features

- ✅ Status for every domain: **available / owned / taken**
- 📅 Domains in your OVH account are marked **owned**, with expiry date, days left and auto-renew status (highlighted 30 days before expiry)
- 💰 Prices for available domains: **1st year**, **2 years** and **yearly renewal** (including active OVH promotions)
- 💱 Display prices in any currency: **USD, EUR, PLN, GBP…** (daily ECB exchange rates)
- 🗓️ Taken domains show **until when they are registered** (RDAP); if the registry hides it, the registration date and its yearly anniversary
- 🔔 Urgent **ntfy** push notification when a taken domain becomes available
- ⚡ Parallel API requests (cURL multi) – fast even with many domains
- 🗂️ Caching of results, prices and exchange rates; **“Check now”** forces a refresh
- 🔌 JSON endpoint (`index.php?format=json`) for cron jobs, scripts and notifications
- 🌙 Light and dark theme (follows the system setting)
- 📦 Zero dependencies – no Composer, just PHP

## 📋 Requirements

- PHP **8.1+** with the `curl` extension (optionally `intl` for internationalized domain names)
- Apache 2.4 (for `.htaccess`) – e.g. XAMPP or shared hosting
- An OVHcloud account and API keys (see below)

## 🚀 Installation

```bash
git clone https://github.com/Pascold/OVH-Domain-monitor.git ovh-domain-monitor
cd ovh-domain-monitor
cp config.env.example config.env
```

Fill in `config.env` and open the page in your browser, e.g. `http://localhost/ovh-domain-monitor/`.

## 🔑 OVH API keys

OVH requires authentication to check domain offers, so you need API keys:

1. Open [eu.api.ovh.com/createToken](https://eu.api.ovh.com/createToken/?GET=/domain/*&GET=/domain&GET=/order/cart/*&POST=/order/cart) (the link pre-fills the rights).
2. Log in, name the application, set **Validity: Unlimited** and make sure the rights are:
   - `GET /order/cart/*` and `POST /order/cart` – availability check
   - `GET /domain` and `GET /domain/*` – your own domains and their expiry dates (optional)
3. Put the generated values into `config.env` as `OVH_APP_KEY`, `OVH_APP_SECRET` and `OVH_CONSUMER_KEY`.

> The key is read-only apart from creating a cart – it cannot order anything or change your account.
> Rights of an existing key cannot be changed; to add the `/domain` rights, generate a new key.

## ⚙️ Configuration (`config.env`)

| Variable             | Description                                                    | Default              |
|----------------------|----------------------------------------------------------------|----------------------|
| `DOMAINS`            | Comma-separated list of domains                                | —                    |
| `OVH_ENDPOINT`       | API region: `ovh-eu`, `ovh-ca`, `ovh-us`                       | `ovh-eu`             |
| `OVH_SUBSIDIARY`     | OVH subsidiary – price list & native currency (`PL`, `FR`, `GB`…) | `PL`              |
| `CURRENCY`           | Display currency (`USD`, `EUR`, `PLN`, `GBP`…), empty = native | subsidiary currency  |
| `PRICES_INCLUDE_TAX` | Show prices incl. (`true`) or excl. (`false`) VAT              | `true`               |
| `CACHE_TTL`          | Availability cache in seconds (`0` = no cache)                 | `600`                |
| `APP_TITLE`          | Page title                                                     | `OVH Domain Monitor` |
| `TIMEZONE`           | Timezone                                                       | `UTC`                |
| `NTFY_URL`           | ntfy server                                                    | `https://ntfy.sh`    |
| `NTFY_TOPIC`         | ntfy topic; empty = notifications off                          | —                    |
| `NTFY_TOKEN`         | ntfy access token (protected topics)                           | —                    |
| `APP_URL`            | Dashboard URL opened when tapping a notification               | —                    |
| `OVH_APP_KEY`, `OVH_APP_SECRET`, `OVH_CONSUMER_KEY` | OVH API keys (required)          | —                    |

Example:

```env
DOMAINS=mycompany.com,mycompany.eu,mycompany.pl
OVH_SUBSIDIARY=PL
CURRENCY=USD
```

## 🔔 ntfy notifications

When a domain that was **taken** at the previous check shows up as **available**, an urgent
(priority 5) push notification is sent to your [ntfy](https://ntfy.sh) topic, including the price.

1. Install the ntfy app ([Android](https://play.google.com/store/apps/details?id=io.heckel.ntfy) / [iOS](https://apps.apple.com/app/ntfy/id1625396347)) and subscribe to a topic.
   On public `ntfy.sh` anyone who knows the topic name can read it – use a long random name.
2. Set `NTFY_TOPIC` (and optionally `NTFY_URL`, `NTFY_TOKEN`, `APP_URL`) in `config.env`.
3. Send a test notification:

   ```bash
   php cron.php --test-ntfy
   ```

Notes:
- Status history is stored in `cache/state.json`; temporary errors don't reset it, so you won't get false alerts.
- The very first check only records statuses – nothing is sent until a domain actually changes.
- Checks run by cron **and** by visiting the dashboard (when the cache has expired) both trigger notifications.
- If sending fails, the notification is retried on the next check.

## 🗓️ When can a taken domain become free?

For taken domains the registry data is fetched via **RDAP** – the official, free JSON successor of WHOIS
(no API key). The right RDAP server for each extension comes from the [IANA bootstrap file](https://data.iana.org/rdap/dns.json);
results are cached for 24 hours.

- **Expiry date published** (e.g. `.com`, `.pl`) → `Registered until 2027-06-18 (in 199 days) · since 2016`
- **Expiry date hidden** → `Registered 2016-06-18 · expiry hidden, next anniversary 2027-06-18` – domains are
  registered for whole years, so the anniversary is the earliest day it can expire
- **No RDAP service** (e.g. `.eu`) → nothing is shown

Taken domains are sorted by expiry date and highlighted 30 days before it; `cron.php` lists them in its report.

> An expired domain is **not released immediately** – registries usually keep it in grace/redemption periods
> for roughly 30–80 days first, and the owner can still renew it. The ntfy alert fires when it is actually available.

## 💰 How prices are calculated

Prices come from the public OVH catalog for your subsidiary (`/order/catalog/public/domain`):

| Column           | Meaning                                                                 |
|------------------|-------------------------------------------------------------------------|
| **1st year**     | Registration price (often a promotional price)                          |
| **2 years**      | 1st year + 2nd year (including an active multi-year promotion, if any)  |
| **Renewal / yr** | Regular yearly renewal price                                            |

If `CURRENCY` differs from the subsidiary's currency, prices are converted at the daily ECB rate
([frankfurter.dev](https://frankfurter.dev)) and marked with `≈`. For exact amounts in your currency, choose
a matching subsidiary (e.g. `GB` for GBP, `FR` for EUR). Premium domains show only the 1st-year price
from the cart, since their renewal price is set by the registry.

## 🔌 JSON API

```
GET /index.php?format=json            # results (from cache)
GET /index.php?format=json&refresh=1  # force a fresh check
```

```json
{
  "ok": true,
  "checkedAt": "2026-12-01T16:30:00+01:00",
  "cached": false,
  "currency": "PLN",
  "pricesIncludeTax": true,
  "convertedPrices": false,
  "results": [
    {
      "domain": "mycompany.pl",
      "status": "available",
      "premium": false,
      "message": null,
      "prices": { "firstYear": 16.69, "twoYears": 54.99, "renewal": 58.99, "promo": "Promo multiyear .PL" }
    }
  ]
}
```

Possible statuses: `available`, `owned` (in your OVH account – includes `expiration` and `autoRenew`), `taken`,
`unknown` (no offers, e.g. unsupported extension), `error`. Owned domains get only the `renewal` price.

## 🔍 How it works

1. A temporary cart is created: `POST /order/cart`
2. Offers are requested for every domain: `GET /order/cart/{cartId}/domain?domain=...`
3. A `create` offer with `orderable: true` → domain is **available**; a `transfer` offer → domain is **taken**
4. Domains listed in `GET /domain` (your account) are marked **owned**; expiry comes from `GET /domain/{name}/serviceInfos`
5. Prices are looked up in the public catalog (cached for 24h) and optionally converted (rates cached for 12h)

## 🔒 Security

- `config.env` is listed in `.gitignore` – it never ends up in the repository
- `.htaccess` blocks access to `.env`, `.md`, `.json` files and the `src/`, `cache/` and `.git/` directories
- `.htaccess` contains a ready-to-use (commented out) **Basic Auth** block for public servers

## 📁 Structure

```
├── index.php                 # Dashboard + JSON endpoint
├── cron.php                  # CLI entry point for scheduled checks
├── src/
│   ├── check.php             # Shared check logic (used by index.php and cron.php)
│   ├── Env.php               # config.env parser
│   ├── OvhDomainChecker.php  # Availability check (OVH API, signed requests)
│   ├── OvhPricing.php        # Prices from the public OVH catalog
│   ├── CurrencyConverter.php # Currency conversion (ECB rates)
│   ├── NtfyNotifier.php      # ntfy push notifications
│   ├── RdapLookup.php        # Registry dates of taken domains (RDAP)
│   └── helpers.php           # Cache, HTTP and formatting helpers
├── cache/                    # Cached data (ignored by git)
├── docs/                     # README screenshot
├── config.env.example        # Configuration template
├── .htaccess
├── .gitignore
└── LICENSE
```

## ⏰ Scheduled checks (cron)

`cron.php` forces a fresh check (so the dashboard is always up to date) and prints a short text report:
available domains with prices, owned domains expiring within 30 days, and any problems.
It only runs from the command line – web access is blocked.

**Hosting control panel** (e.g. OVHcloud Web Hosting → Cron jobs):

| Field     | Value                                             |
|-----------|---------------------------------------------------|
| Command   | `www/ovh-domain-monitor/cron.php` (path from the hosting root) |
| Frequency | e.g. every hour                                   |
| Language  | PHP 8.1 or newer                                  |

**Linux crontab** (`crontab -e`):

```cron
0 * * * * php /path/to/ovh-domain-monitor/cron.php > /dev/null
```

**Without CLI access** – call the dashboard URL instead:

```cron
*/30 * * * * curl -s "https://your-domain.com/ovh-domain-monitor/?format=json&refresh=1" > /dev/null
```

## 📄 License

[MIT](LICENSE) © Pascold

---

Data provided by the [OVHcloud API](https://api.ovh.com/). This is an independent project, not affiliated with or endorsed by OVHcloud.
