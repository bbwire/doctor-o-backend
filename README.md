<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Doctor O API

Laravel API for Dr. O. Base path: `/api/v1`. Auth: Laravel Sanctum bearer tokens.

- **API contract:** `docs/API_CONTRACT.md`
- **Run tests:** `php artisan test`
- **Format code:** `vendor/bin/pint`

### Environment

Copy `.env.example` to `.env`, then:

```bash
php artisan key:generate
```

Important variables:

| Variable | Description |
|----------|-------------|
| `APP_KEY` | Required; set via `php artisan key:generate` |
| `APP_URL` | App URL (e.g. `http://localhost:8000`) |
| `APP_FRONTEND_URL` | PWA base URL for links such as password reset (e.g. `https://dro.ug`) |
| `DB_CONNECTION` | `sqlite` (default), `mysql`, etc. |
| `CONSULTATION_SLOT_INTERVAL_MINUTES` | Slot length for consultations (default `60`) |
| `CONSULTATION_AVAILABILITY_WINDOW_DAYS` | Days ahead for availability (default `14`) |

For SQLite (default), ensure `database/database.sqlite` exists or run:

```bash
touch database/database.sqlite
php artisan migrate
```

### Seeders

Seed the database (e.g. admin user for the admin app):

```bash
php artisan db:seed
```

Or run a single seeder:

```bash
php artisan db:seed --class=AdminUserSeeder
```

`AdminUserSeeder` creates an admin user: email `admin@dro.com`, password `2succeeD?`.

### Running the API

```bash
php artisan serve
```

Serves at `http://localhost:8000` by default. Use `--host` and `--port` to change.

### Tests

```bash
php artisan test
```

Feature and unit tests live in `tests/`. Use in-memory SQLite or `.env.testing` if you need a dedicated test environment.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
