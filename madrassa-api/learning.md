# Laravel API Setup Guide — From Zero to Running

A personal reference for setting up a Laravel API on macOS from scratch.

---

## 1. Install PHP and Composer

First check if Homebrew is installed:
```
brew --version
```
If not, install it from https://brew.sh.

Then install PHP and Composer globally:
```
brew install php
brew install composer
```

Verify both work:
```
php -v
composer --version
```

---

## 2. Create a New Laravel Project

Navigate to your project folder and run:
```
composer create-project laravel/laravel .
```
The `.` installs Laravel into the current directory. This generates the full Laravel skeleton including `composer.json`, `artisan`, `app/`, `routes/`, etc.

---

## 3. Install PostgreSQL

Install and start PostgreSQL via Homebrew:
```
brew install postgresql@17
brew services start postgresql@17
```

Verify it's running:
```
brew services list
```
You should see your postgresql version with status **started**.

---

## 4. Create a PostgreSQL User

Connect to the postgres shell:
```
psql postgres
```

If the user already exists and you just need to set/reset the password:
```sql
ALTER USER issamfissoune WITH PASSWORD 'yourpassword';
```

If the user doesn't exist yet:
```sql
CREATE USER issamfissoune WITH SUPERUSER PASSWORD 'yourpassword';
```

Exit the shell:
```
\q
```

---

## 5. Create the Database

Back in the psql shell:
```
psql postgres
```

Then:
```sql
CREATE DATABASE madrassa;
```

Exit:
```
\q
```

---

## 6. Connect with TablePlus

- Open TablePlus → click **+** → select **PostgreSQL**
- Fill in:
  - Host: `127.0.0.1`
  - Port: `5432`
  - User: `issamfissoune`
  - Password: your password
  - Database: `madrassa`
- Click **Test** — should go green
- Click **Connect**

---

## 7. Configure the .env File

Open `.env` in the project root and update the database section:
```
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=madrassa
DB_USERNAME=issamfissoune
DB_PASSWORD=yourpassword
```

Also set:
```
APP_URL=http://localhost:8000
```

---

## 8. Run Migrations

```
php artisan migrate
```

This creates all the default Laravel tables in your database.

---

## 9. Start the Dev Server

```
php artisan serve
```

Runs at `http://localhost:8000` by default.

---

## 10. Test with Postman

- Download Postman from https://www.postman.com
- Create a new request
- API routes are defined in `routes/api.php` and are accessible under `/api/`
- Example: `GET http://localhost:8000/api/user`
- For POST requests: Body → raw → JSON
- Always set the header: `Accept: application/json` so Laravel returns JSON instead of HTML

---

---

## 11. Database Design Concepts

### Migrations
A migration is a **versioned, reversible change to your database structure**. Think of it like git but for your database schema. Every migration has:
- `up()` — applies the change (creates the table, adds the column)
- `down()` — reverses it (drops the table, removes the column)

Laravel tracks which migrations have run in a `migrations` table. Any developer or server can recreate the exact same schema by running `php artisan migrate`.

### Laravel's Default Migrations
When you create a new Laravel project, three migrations come out of the box — don't touch these, Laravel owns them:
- `create_users_table` — for authentication
- `create_cache_table` — stores temporarily cached data to avoid repeated database hits
- `create_jobs_table` — stores background tasks (e.g. sending 200 SMS reminders without making the user wait)

### Relationships
**One-to-many** — one parent can have many payments, but each payment belongs to one parent. Handle this with a **foreign key** on the "many" side (e.g. `parent_id` on the payments table).

**Many-to-many** — one parent can have many students, one student can have many parents. You cannot put a foreign key on either table. You need a **pivot table** (junction table) that sits in the middle holding two foreign keys. Example: `student_parent` with `student_id` and `parent_id`.

### When to use a pivot table
Only for many-to-many relationships. Not for one-to-many. A common mistake is reaching for a pivot table when a simple foreign key is enough.

---

## 12. Module 01 — Database Schema

This is the schema designed for the Payment Overview module. Each table, its purpose, and its columns.

### Why fee_structures has effective_from
Fees change over time (new school year, price increases). You need to know what the fee was *at the time it applied*, not just the current amount. `effective_from` gives you that history.

### Why payments needs both parent_id and student_id
`parent_id` alone is not enough. A parent with two kids at the school makes a payment — which child is it for? You need `student_id` to be explicit about which student's fee is being covered.

### Schema

```
students
- id
- first_name
- last_name
- grade
- enrollment_date

parents
- id
- first_name
- last_name
- phone
- email
- reference_code (unique, format: SCH-YYYY-###, used for bank transfer matching)

student_parent (pivot — many-to-many)
- student_id → students.id
- parent_id  → parents.id

fee_structures
- id
- student_id     → students.id
- monthly_amount
- effective_from (date the fee became active)

payments
- id
- parent_id  → parents.id
- student_id → students.id
- amount
- method     (cash or wire)
- status     (paid / unpaid / partial)
- date
- note
```

### Creating a migration with artisan
```
php artisan make:migration create_students_table
```
This generates a new file in `database/migrations/` with empty `up()` and `down()` methods ready to fill in. Run one command per table.

---

## 13. Auth — httpOnly Cookie vs localStorage

**localStorage** stores the token in the browser's JavaScript memory. Any JS on the page can read it — including malicious injected scripts (XSS). Simple but a real security risk.

**httpOnly cookie** is set by the server. The browser stores it but JavaScript **cannot read it**. Sent automatically with every request. XSS can't steal what it can't read.

For any app handling sensitive or financial data — always use httpOnly cookies. Laravel Sanctum supports this natively for SPA setups (Next.js + Laravel).

---

---

## 14. Migration Column Types — Quick Reference

| Type | Method | Use when |
|---|---|---|
| Short text | `$table->string('column')` | names, emails, codes, phone numbers |
| Long text | `$table->text('column')` | notes, descriptions |
| Whole number | `$table->integer('column')` | counts, quantities |
| Decimal | `$table->decimal('column', 8, 2)` | money (8 digits, 2 decimal places) |
| Date only | `$table->date('column')` | birthdays, enrollment dates |
| Date + time | `$table->timestamp('column')` | when something happened |
| True/false | `$table->boolean('column')` | flags, toggles |
| Foreign key | `$table->foreignId('x_id')->constrained()` | linking to another table |

**Phone numbers are strings, not integers.** A leading `+` or `0` breaks integer storage. Store as `string` with full country code e.g. `+212XXXXXXXXX` — ready for Twilio in Module 05.

---

## 15. Pivot Table Migration (Many-to-Many)

A pivot table has no `id()` — just two foreign keys. Use `foreignId()->constrained()` which automatically links to the `id` of the referenced table:

```php
Schema::create('student_parent', function (Blueprint $table) {
    $table->foreignId('student_id')->constrained()->onDelete('cascade');
    $table->foreignId('parent_id')->constrained()->onDelete('cascade');
});
```

`onDelete('cascade')` means if the parent or student is deleted, the relationship row is automatically cleaned up too.

---

## 16. Models

After writing migrations you create a **Model** for each table. A model is a PHP class that represents a single row in a table. It's how Laravel talks to the database — instead of writing raw SQL you use Eloquent (Laravel's ORM).

Create a model with artisan:
```
php artisan make:model Student
```

This creates `app/Models/Student.php`. Laravel automatically maps it to the `students` table (plural of the model name).

Inside the model you define:
- `$fillable` — columns that are allowed to be mass assigned (security protection)
- Relationships — how this model connects to other models

Example:
```php
class Student extends Model
{
    protected $fillable = ['first_name', 'last_name', 'grade', 'enrollment_date'];

    public function parents()
    {
        return $this->belongsToMany(Parent::class, 'student_parent');
    }
}
```

---

## 17. Eloquent Relationships

| Relationship | Method | Example |
|---|---|---|
| One-to-many (owner side) | `hasMany()` | Parent has many Payments |
| One-to-many (child side) | `belongsTo()` | Payment belongs to Parent |
| Many-to-many | `belongsToMany()` | Student belongs to many Parents |

You define these as methods on the model. Laravel handles the SQL joins for you.

Example — getting all payments for a parent:
```php
$parent = Parent::find(1);
$payments = $parent->payments; // Laravel runs the query automatically
```

---

## 18. Controllers

A controller handles the logic for a route. When a request comes in, the route points to a controller method which does the work and returns a JSON response.

Create a resource controller with artisan:
```
php artisan make:controller StudentController --api
```

The `--api` flag generates only the methods you need for an API (no Blade view methods):
- `index()` — return all students
- `store()` — create a new student
- `show()` — return one student
- `update()` — update a student
- `destroy()` — delete a student

A basic controller method looks like this:
```php
public function index()
{
    return response()->json(Student::all());
}
```

---

## 19. Routes

API routes live in `routes/api.php`. Every route defined here is automatically prefixed with `/api/`.

Register all five resource routes in one line:
```php
Route::apiResource('students', StudentController::class);
```

This creates:
| Method | URL | Controller method |
|---|---|---|
| GET | `/api/students` | `index()` |
| POST | `/api/students` | `store()` |
| GET | `/api/students/{id}` | `show()` |
| PUT | `/api/students/{id}` | `update()` |
| DELETE | `/api/students/{id}` | `destroy()` |

To protect routes so only logged-in users can access them, wrap them in the `auth:sanctum` middleware:
```php
Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('students', StudentController::class);
});
```

---

## 20. Laravel Sanctum — Auth for APIs

Sanctum is Laravel's built-in package for API authentication. It issues tokens to users on login. The token is sent with every subsequent request to prove identity.

Install it:
```
php artisan install:sanctum
php artisan migrate
```

**Login flow:**
1. Frontend sends `POST /api/login` with email and password
2. Laravel verifies credentials
3. Laravel returns a token
4. Frontend stores the token (httpOnly cookie for security)
5. Every future request sends the token in the `Authorization` header: `Bearer <token>`

**Basic auth controller:**
```php
public function login(Request $request)
{
    if (!Auth::attempt($request->only('email', 'password'))) {
        return response()->json(['message' => 'Invalid credentials'], 401);
    }

    $token = $request->user()->createToken('auth_token')->plainTextToken;

    return response()->json(['token' => $token]);
}
```

---

## 21. The Full Request Cycle in Laravel

This is how a request flows from Postman to the database and back:

```
Postman → routes/api.php → Controller method → Model (Eloquent) → Database
                                                                        ↓
Postman ← JSON response ← Controller returns response() ←←←←←←←←←←←←←
```

Every feature you build follows this exact path. Learn this cycle well.

---

## Common Errors and Fixes

| Error | Cause | Fix |
|---|---|---|
| `zsh: command not found: php` | PHP not installed | `brew install php` |
| `composer.json not found` | Empty project folder | Run `composer create-project laravel/laravel .` |
| `Connection refused` on port 5432 | PostgreSQL not running | `brew services start postgresql@17` |
| `role "username" does not exist` | PostgreSQL user missing | `CREATE USER ... WITH SUPERUSER PASSWORD '...'` |
| `role already exists` | User exists, unknown password | `ALTER USER ... WITH PASSWORD '...'` |
| `database does not exist` | DB not created yet | `CREATE DATABASE madrassa;` in psql shell |
