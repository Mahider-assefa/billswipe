# BillSwipe

> **A joke that might be a good idea:** post a bill you can't cover, a billionaire swipes right and pays it. The money goes straight to the biller.

![BillSwipe landing page](docs/screenshot-home.png)

> **Concept project.** By default BillSwipe runs in **demo payment mode**: checkout is simulated and **no real money moves**. All sample bills are fictional.

## How it works

1. **People post a bill**: biller, amount, due date, and a short story.
2. **Billionaires browse** the bills as swipeable cards and swipe right to pay one.
3. **The payment goes to the biller**, so the person never has to chase anyone.
4. Every transaction is recorded in a ledger, and the person can leave a thank-you note.

## Features

- Swipe-style bill feed for payers
- Bill posting with optional image upload
- Wallet with membership fee, top-ups, and a transaction ledger
- Admin approval flow for new bills (configurable)
- Pluggable payment provider: simulated `demo` mode or `chapa`
- Login rate limiting (`login_attempts` table)
- Works on MySQL/MariaDB (XAMPP) or SQLite

## Tech stack

PHP 8 · MySQL / MariaDB (or SQLite) · JavaScript · HTML/CSS

## Run it locally (XAMPP)

1. Install [XAMPP](https://www.apachefriends.org/) and start **Apache** and **MySQL**.
2. Clone this repo into `C:\xampp\htdocs\billswipe`.
3. Copy `config.example.php` to `config.php`.
4. Edit `config.php` and change `admin_email` and `admin_password`.
5. Open `http://localhost/billswipe` in your browser.
6. The database and tables are created automatically on first run.

**No MySQL?** Set `'driver' => 'sqlite'` in `config.php`. No other setup is needed.

## Configuration

| Option | Purpose |
|---|---|
| `payment_provider` | `demo` (no real money) or `chapa` |
| `auto_approve` | `true` publishes bills instantly; use `false` in production |
| `seed_demo` | Adds 10 labelled sample bills on first run; use `false` in production |
| `service_rate` | Percentage added on top of each paid bill |
| `max_bill_cents` | Largest bill a person can post |

## Security notes

- `config.php` is git-ignored and blocked from web access.
- Keep `payment_provider` on `demo` unless you have completed Chapa setup and testing.
- Change the default admin credentials before first run.

## Roadmap

- [ ] Live demo deployment
- [ ] Email notifications when a bill is paid
- [ ] Automated tests for the payment flow
- [ ] Biller verification

## Author

Built by **[Mahider Assefa]**,[mahiderassefa21@gmail.com]



## License

MIT
