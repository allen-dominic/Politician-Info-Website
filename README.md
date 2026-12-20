# LACE: Legislative Accountability & Constituent Engagement

LACE is a web platform designed to make federal legislative information easier to find,
understand, and discuss. This project was created as a group project using Scrum team
practices.

## Features

- Browse current legislators and filter them by state, political party, and chamber
- Search legislators and bills
- View recent legislation and legislative details
- Compare legislators, including their voting records and sponsored legislation
- Participate in bill discussions through comments and support/oppose feedback
- Submit sources and report issues
- Create accounts, maintain profiles, and access moderator or administrator tools
- Import and refresh congressional data from the Congress.gov API

## Stack

- HTML & CSS
- JavaScript
- PHP
- MySQL
- Congress.gov API

## Prerequisites

Before running the project, install or obtain:

- PHP 8.1 or newer, with the `mysqli`, `cURL`, and `session` extensions enabled
- MySQL 8 or newer
- A MySQL database named `Group2` with the project's required tables and schema
- A Congress.gov API key
- A local web server capable of serving PHP, such as PHP's built-in server

## Configuration

1. Create or import the `Group2` MySQL database schema.
2. Update the database host, username, password, port, and database name in
   `laceDatabase.php` if they differ from the project defaults.
3. Replace the Congress.gov API key placeholder in `syncCongress.php` with a valid API
   key.

Do not commit real database passwords or API keys to source control.

## Running the Project

From the project directory, start the PHP development server:

```bash
php -S localhost:8000
```

Then open <http://localhost:8000/> or <http://localhost:8000/home.html> in a browser.

The site uses PHP endpoints for authentication, profile data, discussions, database
queries, and congressional data synchronization. It must be served through PHP rather
than opened directly as static files.

