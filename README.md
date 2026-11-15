# Hostel Ballot API

Backend API for the hostel ballot system. It manages hostels, blocks, rooms and beds, lets admins put students in bedspaces, and lets admins and students log in with their admin ID or student ID.

Built with **Laravel** and **MySQL**, using **Laravel Sanctum** for token authentication. The frontend is a separate **Next.js** project (`hostel-ballot`) that calls this API from its server.

> **Status:** work in progress. Login, admin protection, the dashboard numbers, block and room browsing with filters, room editing, student search and manual bed assignment are done. The ballot itself, removing a student from a bed and the student-facing pages are not built yet.

## How it is put together

| Part | Where it runs |
| ---- | ------------- |
| This API (Laravel, in a Docker container) | Render, free web service, Frankfurt |
| Database (MySQL 8) | Aiven, free plan, Frankfurt |
| Frontend (Next.js, project `hostel-ballot`) | Separate project. Runs locally with `npm run dev` for now |

The API and the database are in the same region on purpose. Every request makes several database calls, and each one is slow when they are far apart.

## Requirements

- PHP 8.4 or higher (the Composer packages in `composer.lock` need 8.4.1 or higher)
- Composer
- MySQL 8 (or MariaDB, see "Database scripts")
- Laravel version: _fill in (run `php artisan --version`)_

## Local setup

1. Install the dependencies:
    ```bash
    composer install
    ```
2. Copy the environment file and generate the app key:
    ```bash
    cp .env.example .env
    php artisan key:generate
    ```
3. Create the database and load the scripts in `database/aiven/` (see "Database scripts" below).
4. Open `.env` and set the database. For the hosted database use the host, port, user and password from the Aiven service page, and add the certificate:
    ```
    DB_CONNECTION=mysql
    DB_HOST=<aiven host>
    DB_PORT=<aiven port>
    DB_DATABASE=defaultdb
    DB_USERNAME=avnadmin
    DB_PASSWORD=<aiven password>
    MYSQL_ATTR_SSL_CA=/full/path/to/hostel-api/certs/ca.pem

    SESSION_DRIVER=file
    CACHE_STORE=file
    QUEUE_CONNECTION=sync
    ```
    For a local XAMPP database use `DB_HOST=127.0.0.1`, your port (often `3306`, sometimes `3307`), `DB_DATABASE=hostel_ballot`, `DB_USERNAME=root` and no certificate line.
5. Create the Laravel tables (this only creates `migrations` and `personal_access_tokens`):
    ```bash
    php artisan migrate
    ```
6. Start the server:
    ```bash
    php artisan serve
    ```
    The API runs at `http://127.0.0.1:8000/api`.

A local database is much faster than the hosted one while developing. Use the hosted one when you need to share data or test the deployed setup.

## Database scripts

Most tables were **created by hand in SQL, not by Laravel migrations**, so the scripts in `database/aiven/` are the source of truth. Run them **in this order**, on an empty database:

| File | What it does |
| ---- | ------------ |
| `aiven_01_schema.sql` | Creates every table and the `room_status_view` view |
| `aiven_02_triggers.sql` | Creates the procedure and three triggers that keep each room's status correct. Safe to run again |
| `aiven_03_seed.sql` | Loads the hostel: 1 hostel, 11 blocks, 584 rooms and 2,680 beds |

With the MySQL client (replace the values, and run it from the project folder):

```bash
mysql -h <host> -P <port> -u avnadmin -p --ssl-ca=certs/ca.pem defaultdb < database/aiven/aiven_01_schema.sql
```

DBeaver works too: open each file in a SQL editor and run it as a script (Alt + X). phpMyAdmin is not practical for the hosted database, because it makes many small queries and the distance makes it very slow.

Then create the Laravel tables with `php artisan migrate`.

**Never run `php artisan migrate:fresh` or `migrate:rollback`.** They drop tables, including the hand-made ones. The default Laravel migrations for `users`, `cache` and `jobs` were deleted on purpose. In the `personal_access_tokens` migration, `tokenable_id` is a string (`varchar(10)`), not a number, because user IDs are strings like `U001`.

**Do not re-run `aiven_03_seed.sql` once students have beds.** It deletes every bed under hostel `H001`, so real allocations would be lost.

### Things the scripts handle for the hosted MySQL

These are the reasons the scripts look the way they do. If you change them, keep these in mind:

- **Every table needs a primary key**, including temporary tables. Aiven refuses tables without one (error 3750).
- **Text columns use an explicit collation** (`utf8mb4_general_ci`), because Aiven's default is different and mixing them fails (error 1267).
- **The procedure and triggers have single-statement bodies**, so no `DELIMITER` lines are needed and the file runs in any tool.
- **Triggers may be refused** with error 1419 (not enough privileges while binary logging is on). If so, skip `aiven_02_triggers.sql`. The seed still works, but room status then has to be updated by the API.

The scripts were tested on MySQL 8. They should also work on MariaDB (XAMPP), but test them first. The older files `schema_update.sql` and `seed_hostel.sql` were for the first local MariaDB setup and are no longer needed.

### Tables

| Table              | Purpose                                                                                  |
| ------------------ | ---------------------------------------------------------------------------------------- |
| `users`            | Login accounts (`user_id`, `email`, `password_hash`, `role`)                             |
| `admins`           | Admin profile, one per admin user (`admin_id`)                                           |
| `students`         | Student profile, one per student user (`student_id` is the matric number)                |
| `hostel_details`   | Hostels                                                                                  |
| `blocks`           | Blocks in a hostel. **Gender is stored here** (`gender_type`), because hostels are mixed |
| `rooms`            | Rooms in a block. **Status lives here.** `room_type` is `S` (4 beds), `L` (6 beds) or `Other` |
| `beds`             | Beds in S and L rooms. Status is `Available` or `Allocated`, and `student_id` says who holds it |
| `room_status_view` | View used by the API: each room with its status and its available and allocated bed counts |

All primary keys are `varchar(10)` strings that you supply yourself (for example `H001`, `B001`, `R0001`). They are not auto-incremented. Admin IDs and student IDs must never overlap, because login looks up both. Room IDs run `R0001` to `R0584`, and bed IDs look like `R0007-1`. Room numbers are stored as numbers, so `001` is stored as `1`.

### Room and bed status

**Rooms** hold the room status, in `rooms.status`:

| Room status | Meaning                                                               |
| ----------- | --------------------------------------------------------------------- |
| Available   | An S or L room with at least one free bed                             |
| Allocated   | An S or L room where every bed is taken (the room is full)            |
| Utility     | Common rooms. They have no beds                                       |
| Restricted  | Store, offices, and bedrooms marked unavailable. Restricted bedrooms keep their beds but cannot be assigned |

**Beds** only hold `Available` or `Allocated`, plus `student_id`:

- A bed is `Allocated` exactly when it has a student, and `Available` when `student_id` is empty. The database rejects any bed that has only one of the two.
- A student can hold only one bed.
- `Utility` and `Restricted` non-bedrooms (`room_type` = `Other`) have capacity 0 and no beds.

**Triggers keep the room status correct.** Whenever a bed is added, changed or removed, the stored procedure `refresh_room_status` recalculates that room's status. They only touch rooms whose status is `Available` or `Allocated`, so `Utility` and `Restricted` rooms keep the status you set.

**Limit to remember:** MySQL does not allow a statement to read the `rooms` table while a trigger it fires is updating it. An update to `beds` that also reads `rooms` (for example `WHERE room_id IN (SELECT room_id FROM rooms ...)`) fails with error 1442. Update beds by their own ID, which is what Eloquent does by default.

Ground floor is floor `1`. Floors run from `1` to `blocks.total_floors`.

## Authentication

- Users log in with their **admin ID or student ID** plus password, not email.
- Login returns a Sanctum token. Send it on every protected request:
    ```
    Authorization: Bearer <token>
    Accept: application/json
    ```
- Always send `Accept: application/json`, or Laravel may return an HTML page instead of a JSON error.
- Roles are `admin` and `student`. The `admin` middleware (`app/Http/Middleware/AdminOnly.php`) returns `403` to anyone else.
- Tokens do not expire yet (see "Not built yet").

### Creating users

There is no sign-up route. Create accounts with tinker, which hashes the password for you (do not paste a hash by hand, because tinker escapes `$` as `\$` and the copy breaks):

```bash
php artisan tinker
```

An admin:

```php
App\Models\User::create(['user_id' => 'U001', 'email' => 'admin@example.com', 'password_hash' => Illuminate\Support\Facades\Hash::make('CHOOSE-A-PASSWORD'), 'role' => 'admin']);
App\Models\Admin::create(['admin_id' => 'A001', 'user_id' => 'U001', 'first_name' => 'First', 'last_name' => 'Last']);
```

A student (the gender must be `Male` or `Female`, because assignment matches it to the block):

```php
App\Models\User::create(['user_id' => 'U801', 'email' => 'student@example.com', 'password_hash' => Illuminate\Support\Facades\Hash::make('CHOOSE-A-PASSWORD'), 'role' => 'student']);
App\Models\Student::create(['student_id' => '230367070', 'user_id' => 'U801', 'first_name' => 'First', 'last_name' => 'Last', 'gender' => 'Female', 'level' => 300, 'department' => 'Medicine and Surgery']);
```

IDs are at most 10 characters and must be unique. A valid password hash starts with `$2y$` and is 60 characters long.

## API endpoints

Base URL: `https://<your-render-address>/api` (or `http://127.0.0.1:8000/api` locally). Always use `https://` for the hosted address (see "Frontend").

| Method | Endpoint | Access | Description |
| ------ | -------- | ------ | ----------- |
| POST   | `/login` | Public | Body: `id`, `password`. Returns `token` and `user` |
| GET    | `/me` | Logged in | Current user with their admin or student profile |
| POST   | `/logout` | Logged in | Deletes the current token |
| GET    | `/hostels` | Admin | Hostels with blocks, rooms and beds |
| GET    | `/stats/rooms` | Admin | Room counts: `total_rooms`, `available_rooms`, `allocated_rooms`, `restricted_rooms`, `utility_rooms` |
| GET    | `/blocks/numbers` | Admin | Just the block numbers and genders (light, for navigation buttons) |
| GET    | `/blocks` | Admin | All blocks with a quick room summary |
| GET    | `/blocks/{number}` | Admin | One block: gender, floors, every room and its status, plus block totals |
| GET    | `/blocks/{number}/floors` | Admin | One row per floor, plus block totals: rooms by status, small and large rooms, `total_bedspaces`, `allocated_bedspaces`, `available_bedspaces` |
| GET    | `/rooms` | Admin | Filterable, paginated room list (see below) |
| GET    | `/rooms/{roomId}` | Admin | One room with each bedspace and the student in it (name, matric number, course, level), or `null` if vacant |
| PATCH  | `/rooms/{roomId}` | Admin | Edit a bedroom (see below) |
| GET    | `/students/search` | Admin | Student search by name or matric number (see below) |
| POST   | `/beds/{bedId}/assign` | Admin | Put a student in a vacant bedspace (see below) |

Blocks are looked up by **block number**. Block numbers are only unique within a hostel. If two hostels share a number, the API returns `409`, and you add `?hostel_id=H001` to pick one. The route `/blocks/numbers` must stay above `/blocks/{number}` in `routes/api.php`, and `{number}` is restricted to digits.

### Room list filters

`GET /rooms` accepts these optional query parameters. Filters combine with AND, and a filter that is left out (or set to `all`) is skipped.

| Parameter   | Values                                                    | Description                                         |
| ----------- | --------------------------------------------------------- | --------------------------------------------------- |
| `block`     | A block number, or `all`                                  | Rooms in that block                                 |
| `floor`     | A floor number, or `all`                                  | Rooms on that floor                                 |
| `status`    | `available`, `allocated`, `restricted`, `utility`, `all`  | The room's status. Anything else gives `422`        |
| `search`    | Digits                                                    | Room numbers that start with this value             |
| `hostel_id` | A hostel ID                                               | Only needed if two hostels share a block number     |
| `per_page`  | 1 to 100 (default 20)                                     | Page size                                           |
| `page`      | A page number                                             | Which page to return                                |

Example: `GET /rooms?block=1&floor=2&status=available&search=2`

Each room in `data` has `room_id`, `room_number`, `block_number`, `floor_number`, `gender_type`, `room_type`, `capacity`, `allocated_beds`, `available_beds` and `room_status`. Pagination info (`current_page`, `last_page`, `total`, `from`, `to`) comes with it.

### Editing a room (`PATCH /rooms/{roomId}`)

Send any of these in a JSON body. Everything is applied together, or nothing is (a refused change leaves the room as it was):

| Field | Values | What it does |
| ----- | ------ | ------------ |
| `room_type` | `S` or `L` | Changes the bed count. Small to large adds Bed E and Bed F. Large to small removes them, and is refused if either holds a student |
| `gender_type` | `Male` or `Female` | **Changes the whole block's gender**, because gender belongs to the block. Refused if students of the other gender are already in that block |
| `restricted` | `true` or `false` | `true` marks the room unavailable (status `Restricted`) and is refused while students are in it. `false` puts it back to `Available` or `Allocated` |

Only bedrooms can be edited. Common rooms, offices and stores answer `422`.

### Student search (`GET /students/search`)

| Parameter | Values | Description |
| --------- | ------ | ----------- |
| `q` | 2 to 50 characters | Matches the start of a matric number, first name or last name, or any part of the full name |
| `gender` | `Male` or `Female` | Only students of that gender |
| `unallocated` | `1` | Only students without a bedspace |

It returns at most 5 students (`matric_number`, `name`, `department`, `level`, `gender`, `allocated`) and never returns phone numbers. It allows 120 requests a minute.

### Assigning a bed (`POST /beds/{bedId}/assign`)

Body: `{ "student_id": "230367070" }`. The bed is locked while it is checked, so two admins cannot take it at the same moment. It answers:

| Status | When |
| ------ | ---- |
| `200` | The student is now in the bed |
| `404` | The bed or the student does not exist |
| `409` | The bed was just taken, or the student already has a bed |
| `422` | The room is Utility or Restricted, the student has no gender recorded, or the student's gender does not match the block |

It allows 30 requests a minute.

## Frontend

The Next.js app (`hostel-ballot`) is a separate project with its own `.env.local`:

```
API_URL=https://<your-render-address>/api
```

- **Always use `https://`.** Render answers `http://` requests with a redirect, and the redirect removes the `Authorization` header. The login still works (it needs no header), but every request after it fails with `Unauthenticated`, which looks like a login that keeps sending you back to the login page.
- The login runs on the Next.js **server**. It calls `POST /login`, then stores the token in an **httpOnly cookie**. The token is never put in `localStorage` and browser JavaScript cannot read it.
- Pages, server actions and route handlers read the cookie and send it to this API as the Bearer token.
- Client components cannot call this API directly. Because the browser never calls the API, CORS settings do not matter.
- Restart `npm run dev` after changing `.env.local`.

## Deploying to Render

The API runs from the `Dockerfile` in this project (made with Fly.io's Laravel template, with the `.fly/` folder it copies). It builds with PHP 8.4 and has no Node stage, because the API serves no frontend assets.

1. Push the project to a private GitHub repository. Check that `Dockerfile`, `.fly/` and `certs/ca.pem` are committed, and `.env` is not.
2. In Render: **New** → **Web Service** → pick the repository. Runtime **Docker**, region **Frankfurt** (a service's region cannot be changed later), instance type **Free**, health check path `/up`.
3. Add these environment variables (names are the real ones; fill in the values from your own services):

    ```
    APP_ENV=production
    APP_DEBUG=false
    APP_URL=https://<your-render-address>
    APP_KEY=<from: php artisan key:generate --show>
    LOG_CHANNEL=stderr
    LOG_LEVEL=info
    SESSION_SECURE_COOKIE=true
    SESSION_DRIVER=file
    CACHE_STORE=file
    QUEUE_CONNECTION=sync
    DB_CONNECTION=mysql
    DB_HOST=<aiven host>
    DB_PORT=<aiven port>
    DB_DATABASE=defaultdb
    DB_USERNAME=avnadmin
    DB_PASSWORD=<aiven password>
    MYSQL_ATTR_SSL_CA=/var/www/html/certs/ca.pem
    PORT=8080
    PHP_PM_MAX_CHILDREN=4
    PHP_PM_START_SERVERS=2
    PHP_MIN_SPARE_SERVERS=1
    PHP_MAX_SPARE_SERVERS=2
    ```

    `PORT=8080` is the port the container's nginx listens on. The four `PHP_PM_...` values keep the number of PHP workers low enough for the free instance's memory. The password and `APP_KEY` go only in Render's settings, never in a file.
4. Every push to `main` redeploys. Changing an environment variable also redeploys.

**The free plan sleeps** after 15 minutes without traffic, and the first request afterwards takes up to about a minute to wake it. The login is also slow on a free instance (password checking needs CPU). A paid instance removes both.

`bootstrap/app.php` trusts the hosting proxy (`$middleware->trustProxies(at: '*')`) so Laravel knows the request came over HTTPS.

### Alternative: Fly.io

The project also has a `fly.toml` and works on Fly.io (`fly deploy`). If the build service times out, use `fly deploy --depot=false`. Fly's trial is short and needs a card for longer use. Fly stores the database password as a secret (`fly secrets set DB_PASSWORD=...`).

## Code layout

```
app/
  Http/Controllers/
    AuthController.php       login, me, logout
    BlockController.php      block list, numbers, detail, floors overview
    DashboardController.php  room stats
    RoomController.php       room list, room detail, room edit
    StudentController.php    student search
    BedController.php        bed assignment
  Http/Middleware/
    AdminOnly.php            blocks non-admin users
  Models/
    StringKeyModel.php       base class: string keys, no timestamps
    User, Admin, Student, HostelDetail, Block, Room, Bed
routes/api.php               all API routes
bootstrap/app.php            middleware aliases, trusted proxies
database/aiven/              the three SQL scripts
Dockerfile, .fly/            the container build used on Render and Fly
certs/ca.pem                 the database's public certificate (not a secret)
```

Because the tables use custom key names, every relationship in the models spells out its foreign key and local key. This is why they look different from most Laravel tutorials. The block, room and stats endpoints read `room_status_view`, which reads `rooms.status`.

## Testing the API

Use Postman or Thunder Client.

1. `POST /login` with `{"id": "A001", "password": "..."}`.
2. Copy the token and set it under Authorization → Bearer Token.
3. Call any protected endpoint. A student token gets `403` on every admin route.

## Troubleshooting

| Problem | Likely cause |
| ------- | ------------ |
| Login works, but every request after it says `Unauthenticated` (and the site keeps returning to the login page) | `API_URL` uses `http://`. The redirect to `https://` drops the `Authorization` header. Use `https://` and restart the frontend |
| `Unauthenticated` when opening an endpoint in the browser | Normal. Protected routes need the Bearer token, so test them in Postman |
| `401` instead of data | Missing or wrong Bearer token, or missing `Accept: application/json` |
| `403 Forbidden` | The logged-in user is not an admin |
| The first request is very slow (up to a minute) | The free Render service was asleep. The next ones are fast |
| Every request is slow, even when awake | The API and database are in different regions, or you are on a hosted database from far away. Use a local database for development |
| `This password does not use the Bcrypt algorithm` | `password_hash` is not a valid bcrypt hash. Create the account with tinker and `Hash::make` |
| `Table 'room_status_view' doesn't exist` | The view was not created. Run `aiven_01_schema.sql` |
| `Unable to create or change a table without a primary key` (3750) | The host requires primary keys on every table, including temporary ones |
| `Illegal mix of collations` (1267 or 1270) | A column or temporary table used a different collation from `utf8mb4_general_ci` |
| `You do not have the SUPER privilege and binary logging is enabled` (1419) | The host does not allow triggers for this user. Skip `aiven_02_triggers.sql` |
| `1442 Can't update table 'rooms' in stored function/trigger` | A statement on `beds` also reads `rooms`. Update beds by their own ID |
| A room's status looks wrong | The triggers are missing. Run `SHOW TRIGGERS;`. There should be `beds_after_insert`, `beds_after_update` and `beds_after_delete` |
| `Block not found` on `/blocks/numbers` | In `routes/api.php`, `/blocks/numbers` must come before `/blocks/{number}`, and `{number}` must be restricted to digits |
| `422 Invalid status` on `/rooms` | `status` is not one of the allowed values listed above |
| Docker build fails at `composer install` saying a package needs PHP 8.4 | The `PHP_VERSION` build argument and the first lines of the `Dockerfile` must say 8.4 |
| Fly build says "depot builder timed out" | Run `fly deploy --depot=false` |
| `#1558 Column count of mysql.proc is wrong` (old XAMPP) | Run `mysql_upgrade`, restart MySQL and retry |

## Not built yet

- The ballot itself (assignment is manual, by an admin)
- Removing or moving a student out of a bed
- Student-facing endpoints (their own room, bedspace and roommates)
- Editing a room's floor, number or block, and creating or deleting hostels, blocks and rooms through the API
- Login rate limiting, token expiry and change-password

## Security notes

- Never commit `.env`. The database password lives in Render's settings (or Fly's secrets) only.
- Keep the GitHub repository private.
- The frontend hides admin pages from students, but the real protection is the API: every admin route answers `403` to a student's token.
- Assignment rules (gender, one bed per student, restricted rooms) are enforced here in the API, not only in the frontend.
