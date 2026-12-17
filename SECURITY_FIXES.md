# vAPI security fixes

Branch `security-fixes`, PR #1 into this fork's `master` (the fork's default branch).
The Laravel app is in `vapi/`. API routes are mounted under `/vapi` (see `RouteServiceProvider`).

| # | Flaw | Endpoint | Fixed in |
|---|------|----------|----------|
| 1 | BOLA (read and update another user's record) | `GET` and `PUT /vapi/api1/user/{id}` | `API1UsersController` |
| 2 | Mass assignment (client sets its own `credit`) | `POST /vapi/api6/user` | `API6Users`, `API6UsersController` |
| 3 | SQL injection (login query built by string concatenation) | `POST /vapi/api8/user/login` | `API8UsersController` |

Tests: `vapi/tests/Feature/Api1BolaTest.php` runs against the real endpoint and passes in CI
(GitHub Actions check on PR #1). `vapi/tests/Feature/TenantIsolationTest.php` documents the
payroll tenant model and is skipped, because vAPI has no tenant schema.

---

## 1. BOLA: `GET` and `PUT /vapi/api1/user/{id}`

**Vulnerable code** (`master`, `API1UsersController`):

```php
// show()
$validuser = API1Users::where('username',$user->getUsername())->where('password',$user->getPassword())->count();
if($validuser>0)
{
    return API1Users::find($id);          // any id, not the caller's
}

// update()
if($validuser>0)
{
    $user = API1Users::findorFail($id);   // any id, not the caller's
    $user->update($request->all());
    return $user;
}
```

The token is checked only for being *valid*. It is never tied to the `{id}` in the path, so any
logged-in user can read any user's record, and overwrite any user's username or password
(account takeover).

**Reproduce:** Postman collection (`postman/vAPI.postman_collection.json`), requests
**API1 > Get User** (`GET /vapi/api1/user/{{api1_id}}`) and **API1 > Update User**
(`PUT /vapi/api1/user/{{api1_id}}`). Send them with one user's valid `Authorization-Token` and
`{{api1_id}}` set to a different user's id. Before the fix: 200 with the other user's record, or
their record overwritten. After: 404 `notFound`, nothing changed.

**Fix:** fetch the caller's own record, and return 404 for any other `{id}` on both GET and PUT.
404 rather than 403, so the API does not confirm that the record exists.

```php
$validuser = API1Users::where('username',$user->getUsername())->where('password',$user->getPassword())->first();

if($validuser)
{
    if((string)$validuser->id !== (string)$id)
    {
        return response(json_encode(array("success"=>"false","cause"=>"notFound")), 404)
        ->header('Content-Type', 'application/json');
    }

    return $validuser;                     // update(): $validuser->update($request->all()) first
}
```

**Proof:** `Api1BolaTest` has four tests: read own (200), read another (404), update own (200,
row changed), update another (404, row unchanged). Run against the original code, both "another
user" tests fail with a 200, so the tests detect the flaw, not just the fix.

---

## 2. Mass assignment: `POST /vapi/api6/user`

**Vulnerable code** (`master`):

```php
// API6Users model
protected $fillable=['name','username','password','credit'];

// API6UsersController::store()
return API6Users::create(json_decode($request->getContent(), true))->makeHidden('credit')->toArray();
```

The whole request body is passed to `create()`, and `credit` is fillable, so a new user can
register with any balance they like. Hiding `credit` in the response does not stop it being
written.

**Reproduce:** Postman request **API6 > Create User** (`POST /vapi/api6/user`) with a `credit`
field added to the JSON body, then **API6 > Get User** (`GET /vapi/api6/user/me`) as that user.
Before the fix: the stored credit is the client's value. After: it is always 0.

**Fix:**

```php
// API6Users model: credit is no longer fillable
protected $fillable=['name','username','password'];

// API6UsersController::store(): credit is set server-side
$user = API6Users::create(json_decode($request->getContent(), true));
$user->credit = 0;
$user->save();

return $user->makeHidden('credit')->toArray();
```

Removing `credit` from `$fillable` protects every `create()` and `update()` path on the model,
not just this endpoint.

---

## 3. SQL injection: `POST /vapi/api8/user/login`

**Vulnerable code** (`master`, `API8UsersController::login()`):

```php
$user = DB::table('a_p_i8_users')
            ->select('username','authkey')
            ->whereRaw("username='".$request->input('username')."' AND password='".$request->input('password')."'")
            ->first();
```

User input is concatenated into raw SQL, so a crafted username can change the query's logic and
log in without a valid password.

**Reproduce:** Postman request **API8 > User Login** (`POST /vapi/api8/user/login`), the API8
challenge in vAPI's own collection. Before the fix, input in the `username` field becomes part of
the SQL statement. After, it is sent as a bound parameter, so it can only ever match a username.

**Fix:** parameter bindings, so input is always treated as data, never as SQL.

```php
->where('username', $request->input('username'))
->where('password', $request->input('password'))
```

A `TODO` notes that passwords are still stored and compared in plaintext; they should be hashed
with bcrypt (`Hash::make` / `Hash::check`).

---

## 4. Tenant isolation test

vAPI is user-level: one flat users table, no company or tenant. `TenantIsolationTest` is written
against the payroll model in the brief, with these assumptions:

- `Company`, `User`, `Employee` and `Payslip` models exist. Payslips and employees belong to a
  company through `company_id`, and a user belongs to one company.
- `actingAsCompanyUser($user)` returns auth headers for that user.
- `GET /api/v1/payslips/{id}` and `PATCH /api/v1/employees/{id}` are scoped to the caller's
  company and return 404 (not 403) for another company's records.

The test asserts that a Company A user can read their own payslip but gets 404 for Company B's,
and cannot change a Company B employee's M-Pesa payout number (record unchanged in the database).
It is skipped in `setUp()` because these models do not exist in vAPI; the method bodies are the
intended test. `Api1BolaTest` is the same assertion run for real, with "another user" standing in
for "another tenant".

### Scoping every query by tenant

Do not rely on each controller remembering a `where('company_id', ...)`. Put it in one place:

```php
trait BelongsToCompany
{
    protected static function bootBelongsToCompany()
    {
        // Every query on the model is filtered to the caller's company.
        static::addGlobalScope('company', function (Builder $q) {
            $q->where($q->getModel()->getTable().'.company_id', auth()->user()->company_id);
        });

        // New records always get the caller's company, never a client-sent one.
        static::creating(function ($model) {
            $model->company_id = auth()->user()->company_id;
        });
    }
}
```

- Every tenant-owned model (`Employee`, `Payslip`, ...) uses the trait, and `company_id` is never
  in `$fillable`.
- Use route model binding (`Payslip $payslip`). The global scope applies to the lookup, so a
  cross-tenant id simply is not found and Laravel returns 404.
- Add a test, or a CI check, that fails if a model with a `company_id` column does not use the
  trait, so the next endpoint cannot forget it.
- Bypassing the scope (`withoutGlobalScope`) is only allowed in reviewed admin or reporting code.

---

## 5. Short answers

**(a) SSRF via a webhook URL against the GCP metadata server.**
If the server fetches a user-supplied webhook URL, an attacker can register an internal address
such as the metadata server (`metadata.google.internal` / `169.254.169.254`). The server then
requests it from inside the VPC, which can expose instance data, including service-account
access tokens. To block it: allow only `https`, resolve the host and reject private, loopback and
link-local ranges, connect to the IP that was checked (so DNS rebinding cannot swap it), do not
follow redirects, and block the metadata address at the network level for the workload that
sends webhooks, ideally sending them through a dedicated egress proxy.

**(b) Fields that must never be mass-assignable on an employee or payslip.**
`company_id` (tenant), `role` / `is_admin`, salary and pay figures (basic pay, allowances,
deductions, tax, net pay), bank account and branch, M-Pesa / mobile-money number, payslip status
(approved, paid), and ownership keys such as `user_id` / `employee_id`. Set these server-side, or
change them only through dedicated endpoints with their own authorisation and an audit log;
payout details should also need a second approver. Validate input with a `FormRequest` and use
`$request->validated()`, never `$request->all()`.

**(c) Running the tenant-isolation test on every merge request in GitLab CI.**
`.gitlab-ci.yml` in this repo defines a `phpunit` job on a `php:8.0-cli` image, with
`rules: if: $CI_PIPELINE_SOURCE == "merge_request_event"`, so it runs on every merge request. It
installs dependencies and runs `php artisan test` (in-memory SQLite from `phpunit.xml`). To make
it a gate, turn on "Pipelines must succeed" in the project's merge request settings and protect
the target branch, so a failing isolation test blocks the merge.

---

## Verification and known limits

- `php artisan test` passes locally on PHP 8.0.30 (6 passed, 2 skipped), and in GitHub Actions on
  PR #1 (`.github/workflows/tests.yml`, the same command).
- The GitLab job has not been run; there was no GitLab runner or Docker available. The file
  includes a comment on the one line most likely to need adjusting.
- Passwords are still stored and compared in plaintext across vAPI (noted as a `TODO` in API8).
- vAPI's exception handler returns a 500 with `{}` for every exception, including unknown routes.
  It is unchanged, but it means a 404 here always comes from the fix, never from the framework.
- In API1, a wrong password returns 403 from `show()` but 401 from `update()`. This predates
  these changes and was left as is.
