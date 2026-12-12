# Data

Give a WordPress plugin, and its add-ons, custom tables as registered
components on BerlinDB -- installed on activation, repaired when one goes
missing, and with the writes BerlinDB leaves out.

## What it does

BerlinDB gives a plugin cached, queryable custom tables. What every plugin
then writes for itself is the rest: a registry so add-ons can add tables
through the same door, an install that does not wait for wp-admin, a check
for a table that has vanished while its version option says it is fine,
defaults that are worked out rather than literal, a sort order that pages
cleanly, counts and "first one wins" rows that two requests at once cannot
get wrong, and a clean-up of old rows that does not leave their meta behind.

This is that, once. Pair it with
[sugarcommerce/schema](https://github.com/sugarcommerce/schema), which
generates the table classes from one JSON file and makes them extend this
library's Query.

## Features

* Register an object type and its tables, meta table included, in one call,
  from the plugin or any add-on to it
* Install every table on activation, and recreate one that has gone missing
* Fill a new row's column from a function, such as the store's currency
* Page through rows that tie on the sort column without skipping or repeating
* Move a count up or down in one statement, never below nought
* Let exactly one of several simultaneous requests claim a row -- or take
  over one that failed
* Count attempts into a named row atomically, for rate limits
* Clear out rows past their date a batch at a time, meta and cache with them,
  or count them first with a dry run
* Keep each table for so many days -- a registry of tables, each cleared a
  batch at a time within a limit and a time budget, with a preview of what
  is due that shares the deletion's WHERE, and a daily job
* Keep the distinct values of a column -- the countries customers are in --
  in an option, current as rows are written, so a filter dropdown reads no
  table
* Keep what every page draws the same for everybody -- a menu, suggested
  products -- worked out once and kept until it changes: in the object
  cache when it is persistent, otherwise every piece in one option, read
  in one query
* Keep a row's ids at outside services -- a payment, a customer, a price
  in test and in live -- in one table, an id belonging to one row
* Read a list of rows by id in one query, and remember a row that is not
  there rather than asking for it again
* Build each table's Schema once a request, not once per query, and decide
  who may read which column once per user, not per column of every row

## Installation

```bash
composer require sugarcommerce/data
```

## Quick start

The plugin's bootstrap, with the classes sugarcommerce/schema generated:

```php
use SugarCommerce\Data\Components;
use MyShop\Database\Components\Core;

function myshop_components(): Components {
	return Components::instance( 'myshop', [ 'probe' => 'orders' ] );
}

// What the generated Core class calls for each table, and what add-ons call.
function myshop_register_component( string $name, array $args ) {
	return myshop_components()->register( $name, $args );
}

add_action( 'plugins_loaded', function () {
	Core::init();                           // hooks myshop_register_components
	myshop_components()->boot();            // fires it
	myshop_components()->installer->init(); // the hourly missing-table check
} );

register_activation_hook( __FILE__, function () {
	myshop_components()->installer->activate( [ Core::class, 'init' ] );
} );
```

Then anywhere: `myshop_get_order( 12 )`, `myshop_add_order( [ ... ] )` -- the
CRUD functions sugarcommerce/schema generated.

## Registering a component

```php
add_action( 'myshop_register_components', function () {
	myshop_register_component( 'ticket', [
		'schema' => Schemas\Tickets::class,
		'table'  => Tables\Tickets::class,
		'query'  => Queries\Ticket::class,
		'row'    => Rows\Ticket::class,
		'meta'   => Tables\TicketMeta::class, // optional
	] );
} );
```

The table names are put on `$wpdb` at once (`$wpdb->myshop_tickets`, and
the meta table the metadata functions read). The table objects -- each
builds its whole schema to have its CREATE TABLE ready -- are built at once
under cron and on the command line, and everywhere else the first time
something asks for them: a visitor's page or a REST request installs
nothing, and is spared every schema. In the admin a table is built on
`admin_init` (priority 1) only when the version stored for it is behind its
class's (`Component::outdated()` reads the option BerlinDB keeps, from the
class's defaults), in time for BerlinDB's own upgrade check at 10; an admin
page whose tables are current builds none. `{prefix}_build_tables_now`
(filter) decides whether they are all built at once. The query and row are class names, built when used.
`$components->get( 'ticket' )` returns the `Component`: `->table` (or
`->table()`), `->meta`, `->has_meta()`, `->tables()`,
`->class_for( 'query' )`, `->query()`. An
add-on that loads after the plugin has missed the action; it checks
`myshop_components()->is_ready()` and registers outright.

## Hooks

Every hook is the prefix plus a name, so two plugins bundling this library
never hear each other.

| Hook | When |
|---|---|
| `{prefix}_register_components` | Register here |
| `{prefix}_register_component_args` (filter) | Swap a class before it is built -- how an add-on decorates a row |
| `{prefix}_build_tables_now` (filter) | Whether a component's tables are built as it registers |
| `{prefix}_pre_register_component`, `{prefix}_register_component` | Around each registration |
| `{prefix}_components_registered` | Once all are in |
| `{prefix}_get_component`, `{prefix}_get_components` (filters) | On lookup |
| `{prefix}_activated` | After the tables exist on activation |
| `{prefix}_schema_repaired` | A missing table was recreated |
| `{prefix}_count_adjusted` | `adjust()` moved a count |

`hook_prefix` and `function_prefix` can differ from the prefix:
`new Components( 'myshop', [ 'hook_prefix' => 'myshop_db' ] )`.

## Installing and repair

`installer->activate( $register )` registers if nothing has yet (activation
runs before `plugins_loaded`), installs whatever is missing, and fires
`{prefix}_activated`. BerlinDB only compares version numbers, so a table
dropped while its version option stayed reads as current for ever.
`installer->init()` hooks `maybe_repair()` to `admin_init` after BerlinDB's
own upgrade: at most once an hour it looks for each table, forgets the
version of any that is gone, and recreates it. `installer->tables_installed()`
answers "can I query yet?" with one `SHOW TABLES`, and remembers only a yes.
`installer->uninstall()`, from uninstall.php, drops every table with BerlinDB
and clears the `_uninstalled` option BerlinDB leaves behind, so a deleted
plugin leaves nothing; once a site on a network.

## The query base

Generated query classes extend `SugarCommerce\Data\Query`, BerlinDB's Query
with:

```php
// In a generated query class: a new row that leaves `currency` empty gets
// myshop_get_currency() -- from "default_function" in the schema. Updates
// never touch it.
protected $insert_defaults = [ 'currency' => 'myshop_get_currency' ];
```

```php
$query->adjust( $id, 'use_count', 1 );     // UPDATE ... GREATEST( col + 1, 0 )
$query->claim( [ 'event_ref' => $ref ] );  // the id, or null when another request got there first
$query->retake( $id, [ 'failed' => 0, 'pending' => 300 ], [ 'status' => 'pending' ] ); // one retry only
$query->tally( [ 'bucket' => $hash ], 'hits', [ 'date_expires' => $expires ] );       // the count, this one included
$query->sweep( 'date_created', $cutoff, except: [ 'type' => $kept ], limit: 5000 );   // rows removed
$query->sweep_ids( 'date_created', $cutoff, limit: 50 );  // the ids it would remove, oldest first
$query->sweep_count( 'date_created', $cutoff );           // how many, with no limit
```

`query()` puts the id after any single sort column, in the same direction,
so page two always starts where page one stopped. `claim()` keeps the
expected duplicate-key error out of the log; pass the plugin's add function
as its second argument to have its hooks fire. `sweep()` reads the ids first
and deletes by id, so a meta table loses exactly those rows' meta; `where`
and `except` take a value or a list, `dry: true` only counts, and no delete
hooks fire. Both it and `adjust()` drop the cached rows and lists through
core's `wp_cache_delete_multiple()` and `wp_cache_set_last_changed()`, so the
`wp_cache_set_last_changed` action fires as it does for core's tables. `myshop_components()->adjust( 'discount', $id, 'use_count', 1 )`
also fires `{prefix}_count_adjusted`, and `->ask( 'order', $id, 'get_total' )`
reads a row through the plugin's getter and asks it one of its methods.

Rows changed with SQL of your own -- an `UPDATE ... JOIN`, a set at once --
are never seen by BerlinDB, so their cached copies read as they were until
you forget them:

```php
$wpdb->query( "UPDATE {$orders} o JOIN ... SET o.customer_id = ..." );
$query->forget_items( $ids ); // cached copies dropped, lists and lookups by other cached columns started afresh
```

It drops the rows from the group BerlinDB really caches them in (the query's
cache group with its prefix), bumps that group's `last_changed` once, and
does nothing while `wp_suspend_cache_invalidation()` is on.

## Every argument in the cache key

BerlinDB caches a query's ids under a hash of the query vars it registered
-- each column's shorthands and its own controls -- and leaves anything else
out. A var something reads without registering it changes the rows and not
the key, so two queries that differ only there share one cached answer,
whichever ran first. `query()` registers every argument it is given for
that run, so all of them are in the key; one that cannot be serialised (a
closure) turns the result cache off for the run instead. The query
object's defaults are put back after each run, so a var a hook registers
with `set_query_var()` does not filter the object's next query.

`search_columns` take column names, bare or as BerlinDB's own
`{column}_search`:

```php
$query->query( [ 'search' => 'olivia', 'search_columns' => [ 'email', 'name' ] ] );
```

A name that is not a searchable column is left out, and a search with none
left finds nothing -- BerlinDB alone matched `[ 'email' ]` against
`email_search`, found no column, and dropped the search: every row came
back.

## Many rows by id, and rows that are not there

BerlinDB caches a row it found and nothing for one it did not, so a deleted
product asked about for each of a customer's five hundred order lines is
five hundred queries. A lookup that finds nothing -- `get_item()` or
`get_item_by()` on any column -- is now remembered for the rest of the
request, in a non-persistent group (`sugarcommerce_data_absent`) keyed on
the table's `last_changed`. Every write through BerlinDB moves that stamp,
an insert included, and so does `forget_items()`; the miss is then never
consulted again. A read that failed with a database error is not
remembered, and nothing remembered is trusted while
`wp_suspend_cache_addition()` or cache invalidation is suspended.

A list of ids is one query:

```php
$rows = $query->get_items_by_id( $ids ); // by id, in the order asked; missing ids left out
```

Ids already cached are not read again; the rest are read in one `IN ()`
query (and their meta, where the table has a meta table), and each id not
found is remembered as not there, so asking for it later -- alone or in
another list -- reads nothing.

## Retention

How long each table is kept, in one registry: baskets nobody paid for after
half a year, a webhook's record after ninety days, a log after a year.

```php
use SugarCommerce\Data\Retention;

$retention = ( new Retention( 'myshop', [ 'paused' => fn(): bool => myshop_legal_hold() ] ) )
	->register( 'cart', [
		'query'  => Queries\Cart::class,
		'column' => 'date_modified',
		'days'   => fn(): int => (int) apply_filters( 'myshop_cart_retention_days', 180 ),
		'where'  => [ 'order_id' => [ 0 ] ],
		'except' => [ 'status' => [ 'converted' ] ],
		'name'   => fn( object $cart ): string => sprintf( __( 'Basket %d', 'myshop' ), $cart->id ),
		'delete' => 'myshop_delete_cart',
	] )
	->register( 'webhook_request', [
		'sweep' => [ Requests::class, 'prune' ], // ( string $before, int $limit ): int
		'days'  => 365,
		'batch' => 500,
		'limit' => 500,
	] );

$retention->sweep();           // every table, from your daily job -- or listen() for one of its own
$retention->clear( 'cart' );   // one table
$retention->due( 50 );         // [ [ 'id' => 12, 'kind' => 'cart', 'name' => 'Basket 12' ], ... ]
$retention->count();           // how many are due, from one COUNT a table
$retention->remove( $item );   // one row due() listed, if it still is
```

| Setting | Default | |
|---|---|---|
| `query` | | the table's Query: an object, a class name or `( ): Query` |
| `column` | `date_created` | the date a row is aged by |
| `where`, `except` | none | column => value or list a row must, or must not, have |
| `sweep` | | `( string $before, int $limit ): int`, in place of the three above, for what is not rows by a date -- entries inside a record, a store of your own |
| `days` | 0 | an int or `( ): int`; 0 keeps everything |
| `filter` | none | a hook the days go through |
| `preview` | true for a `query` | whether `due()`, `count()` and `remove()` offer the table; never for a `sweep` |
| `name` | `{id} {row id}` | `( object $row ): string`, what `due()` calls a row |
| `delete` | `delete_item()` | `( int $id ): bool`, how `remove()` removes one -- your delete function, so your hooks fire |
| `swept` | none | `( int $removed ): void` after a run removed something: a cache to move |
| `batch` | 1,000 | rows one statement removes |
| `limit` | 0 | rows one run of the table removes; 0 for as many as the budget allows |
| `budget` | 20 | seconds one run of the table spends; no batch is started once they are spent |
| `paused` | none | `( ): bool`; nothing is removed, or due, while it says so |

`batch`, `limit`, `budget` and `paused` are also the registry's own
settings, the defaults for every table (a registry's `paused` and a table's
both hold), with `job` (`{prefix}_retention`) and `clock` (for tests).
`days( $id )`, `periods()` (every table's days), `before( $id )` (the
cut-off, '' while kept for ever) and `paused( $id )` answer what a screen
says. `listen()` hooks the daily WP-Cron job to `sweep()` -- or to a callable
of yours -- and keeps it scheduled from `admin_init`; `schedule()` and
`unschedule()` are for activation and deactivation. A hooked run that stops
with a full batch behind it runs again in a minute.

The preview reads through the query's `sweep_ids()` and `sweep_count()`,
which take `sweep()`'s own arguments, so what a screen lists is exactly
what the job would remove; `remove()` asks again for that one row before it
deletes it, and refuses a kind that is not a previewed table.

## Distinct values, kept

A list screen's "Country" filter wants every country anybody is in: a
SELECT DISTINCT over the whole table on every page, for an answer that
changes when somebody in a new country arrives and hardly ever otherwise.
`Distinct` works it out once and keeps it in an autoloaded option:

```php
use SugarCommerce\Data\Distinct;

$countries = new Distinct( 'myshop_order_countries', [
	'table'  => 'myshop_orders',                // without $wpdb->prefix
	'column' => 'country',
	'prefix' => 'myshop',                       // hears myshop_add_order, _update_, _delete_
	'object' => 'order',                        // and reads a row with myshop_get_order()
	'split'  => [                               // optional: a list for each, `{option}_{list}`
		'column' => 'is_test',
		'lists'  => [ 'test' => 1, 'live' => 0 ],
		'of'     => fn( $is_test ): string => empty( $is_test ) ? 'live' : 'test',
	],
	'clean'  => 'myshop_sanitize_country',      // a new row's value
	'ready'  => 'myshop_tables_installed',
] );
$countries->listen();                           // every request

$countries->get( 'live' );                      // [ 'DE', 'FR', 'US' ]
$countries->forget();                           // worked out again when next wanted
```

A row added with a value the list has not got puts it in where it stands,
reading nothing. A row moved to another value or list, or deleted, forgets
the list it was in -- it may have been the last with that value, and only
the table knows -- and a change to anything else leaves it alone. A write
that goes round the plugin's functions is not seen, so a list is believed
for `lifetime` (a day) and then read again. Without `split.of` a row is in
the list whose value its column equals, a missing one being nought. `row`
(`( int $id ): ?object`) reads a row in place of `{prefix}_get_{object}()`,
and `added()`, `changing()`, `remember()`, `changed()` and `deleted()` can be
called from hooks of your own in place of `listen()`.

## Site-wide pieces, kept

A plugin's pieces that every visitor sees the same -- never one person's --
worked out once and kept between requests. Without a persistent object
cache, which is most sites, they are one option that is not autoloaded, so a
page reads all of them in a single query; with one, each is an entry there.

```php
$kept = new Kept( 'myshop_storefront', [ 'lifetime' => DAY_IN_SECONDS, 'limit' => 100 ] );

$menu = $kept->remember( 'menu:' . $locale, fn() => myshop_menu() );
$new  = $kept->remember( 'new', fn() => myshop_newest(), $when_one_stops_being_new );

add_action( 'myshop_product_saved', [ $kept, 'forget' ] );
```

`forget()` moves a generation (an autoloaded option) as the request ends;
each piece is stored under the generation it was worked out in, so one
worked out before a change and saved after it is never read. A piece lives
until the moment given or the lifetime, whichever is first, and one whose
moment has passed is not kept.

## Ids somewhere else

An order is a checkout session and a payment at one payment service, and
something else at the next; a price is a product and a price at each, once
in test and once in live. A column per id per service is a migration for
every new service. `References` keeps them as rows of one table of the
plugin's own:

| column | |
|---|---|
| `object_type`, `object_id` | whose id it is |
| the service column (`gateway`, `service`, …) | where |
| `mode` | `test`, `live`, or whatever the service calls it |
| `ref_type`, `ref_id` | which id, and the id |
| `date_created`, `date_modified` | |

with a **unique index on (service, mode, ref_type, ref_id)** and an index
on (object_type, object_id). Generate the table like any other.

```php
use SugarCommerce\Data\References;

$refs = new References( 'myshop_gateway_refs', 'gateway' );

$refs->set( 'order', $order_id, 'stripe', 'payment', 'pi_123', 'live' ); // false if another object has it
$refs->get( 'order', $order_id, 'stripe', 'payment' );                   // 'pi_123'; '' for none
$refs->get( 'price', $price_id, 'stripe', 'price', 'test' );             // one mode's
$refs->find( 'stripe', 'payment', 'pi_123' );                            // [ 'object_type' => 'order', 'object_id' => 9, 'mode' => 'live' ]
$refs->clear( 'price', $price_id, 'stripe', 'price', 'test' );          // '' for every mode's
$refs->forget( 'order', $order_id );                                    // all of them, for a deleted row
$refs->prime( 'order', $ids );                                          // a list's, in one query
```

An outside id is one object's. `set()` looks first and says no when
another object has it; two writes racing past the look are settled by the
unique index, and the loser is told false, not shown an error. That is
what a webhook handler leans on: two deliveries describing one payment both
find no order, both make one, and only one can record the payment's id --
the other deletes its own and uses the winner's.

Reading an object's ids is one query for all of them, cached until one is
written; `prime()` reads a page of objects' in one. Finding the object an
id belongs to is one read on the unique index. `set()` replaces the id an
object had for that service, mode and type, and refuses an empty one:
forgetting an id is `clear()`, on purpose, since one lost by accident is an
object made twice at the service the next time anything asks.

## Built once

BerlinDB builds a query's Schema -- every Column in it, booted and
validated -- for each query object, and a plugin makes a query object for
every row it gets by id: one webhook that touched a few thousand orders
built 55,000 Columns. Every row it read was then checked column by column:
the column found by filtering the whole Schema, and `current_user_can()`
asked for it, for every column of every row.

`SugarCommerce\Data\Query` builds each Schema class once a request and
hands it to every later query of that class, remembers what the Schema's
columns have answered, and works out once per user which columns they may
read -- so a cached row is cut down to those in one step. There is nothing
to configure. On a 40-column table:

| | BerlinDB | This |
|---|---|---|
| 2,000 `new Query()` | 3.1 s, 80,000 Columns built | 0.7 s, 40 |
| `query()` of 5,000 cached rows | 1.5 s, 200,000 capability checks | 0.06 s, none |
| 5,000 × `new Query()` then `get_item()` | 11 s | 2.3 s |

Each query also described its eight parsers afresh -- every one building
its operators and sanitising an empty query -- before it was asked
anything: about 0.28 ms a query object, half of what a shop page that
reads a few hundred rows by id cost. The descriptors are only ever read,
so the first query of a class describes them and every later one is handed
a copy pointing at itself: about 0.02 ms a query object. The parsers that
build a run's SQL are still made for each run.

What to know:

* A Schema is the table's declaration. Change it in the Schema class, not
  at run time through `$query->get_schema()->add_column()`: that would now
  reach every query of the class, and lookups already answered would not
  see it. A Schema passed in as an object
  (`new Query( [ 'table_schema' => $schema ] )`) is that query's own, as
  before.
* Which columns a user may read is worked out once per user per request.
  `wp_set_current_user()` switches the answer, and switching back switches
  it back; a capability given to the same user later in the request is not
  seen until the next one. Writes are checked by BerlinDB, as before.
* Only a row asked for by id and already cached is read this way. Anything
  else goes to BerlinDB's own `get_item_by()`, which reads it and caches it
  for next time.

## A list in IN ()

`Sql::in( $values, $type = '%d' )` is the placeholders for a list -- `%d, %d, %d`, one a value -- for between the
brackets of `IN ( … )`, the values handed to `prepare()` beside them. `%s`, `%f` and `%i` too; anything else throws,
so nothing but a placeholder reaches the SQL.

```php
use SugarCommerce\Data\Sql;

$rows = $wpdb->get_results(
	$wpdb->prepare( 'SELECT * FROM %i WHERE order_id IN ( ' . Sql::in( $ids ) . ' )', $table, ...$ids )
);
```

An empty list is `NULL`: `IN ( NULL )` runs and matches no row, where `IN ()` is a MySQL error. `NOT IN ( NULL )`
matches no row either -- not "nothing ruled out" -- so leave a `NOT IN` with an empty list out of the query.

## Bundling with Strauss

The plugin bundles this library and BerlinDB with a prefix, and gives its
add-ons one class to build on:

```php
namespace MyShop\Database;

class Query extends \MyShop\Vendor\SugarCommerce\Data\Query {}
```

Its own generated classes and every add-on's extend `MyShop\Database\Query`
(sugarcommerce/schema's `bases.query`), and add-ons register on the plugin's
registry. An add-on must not bundle a second copy: two registries mean two
installs and two repair checks. A separate plugin bundles its own.

Leave BerlinDB's `autoloader.php` out of the copy. It keeps BerlinDB 2.x's
class names as strings Strauss does not rewrite and `class_alias()`es the
prefixed classes to global `BerlinDB\Database\*` names -- a fatal next to any
other plugin bundling BerlinDB. Nothing here needs it:

```json
"strauss": {
  "exclude_from_copy": { "file_patterns": [ "^berlindb/core/autoloader\\.php$" ] }
}
```

## Security

* SQL injection: every statement goes through `$wpdb->prepare()`, column and
  table names as `%i`, and a column a caller names must be one of the
  table's own before it is used.
* Double spending under load: counts, claims, retakes and tallies are one
  statement each, so two requests at once cannot both see "nothing yet".
* A clean-up that runs away: `sweep()` deletes a bounded batch by id, so it
  cannot hold a lock on a large table or take rows a condition did not name.
  Retention runs it within a limit and a time budget, and not at all while
  paused.
* A row removed from a browser: `Retention::remove()` takes only a
  registered, previewed kind, and only a row its condition still matches.

## Layout

* `src/Components.php`, `Component.php`, `Installer.php`: the registry, one
  table's classes, and installing and repairing them.
* `src/Query.php`: the base query class, with insert defaults and the stable
  order; `src/Traits/Query/Writes.php` (adjust, claim, retake, tally) and
  `Sweep.php` are its race-free writes and its clean-up, and `Shared.php`
  the one Schema a class, its remembered lookups and who may read what.
* `src/Retention.php`: how long each table is kept; `src/Traits/Retention/Preview.php`
  (due, count, remove) and `Schedule.php` (the daily job).
* `src/Distinct.php`: a column's distinct values, kept in an option.
* `src/References.php`: a row's ids at outside services.
* `src/Kept.php`: site-wide pieces, kept in one row until something changes.
* `src/Sql.php`: the placeholders for a list in `IN ()`.

## Requirements

* PHP 8.3 or later
* WordPress 7.2 or later
* BerlinDB 3.1 (`berlindb/core` dev-master)

## License

GPL-2.0-or-later
