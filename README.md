Popular Pages
=============
![CI](https://github.com/wikimedia/popularpages/workflows/CI/badge.svg)

A tool for generating monthly popular pages reports for WikiProjects.

See [the tool's homepage](https://wikitech.wikimedia.org/wiki/Tool:Popular_Pages) for more information.

##### Setting up the bot
* Install PHP 8.3 or later and Composer.
* Copy `config.ini.example` to `config.ini` and add the bot's username and password.
* Run `composer install` from the command line.
* Either run the bot manually or set up a cron job to run it once a month.

##### Connecting to a Wiki Replica during local development

With Toolforge SSH access, open a tunnel from your computer to the replica for the wiki you want to develop against. For English Wikipedia, run this in a separate terminal and keep it open while using the bot.

```sh
ssh -N -o ExitOnForwardFailure=yes -L 127.0.0.1:4711:enwiki.analytics.db.svc.wikimedia.cloud:3306 your-toolforge-username@login.toolforge.org
```

In `config.ini`, set `dbhost` to `127.0.0.1` and `dbport` to `4711`, matching the local port in the tunnel command. Set `dbuser` and `dbpass` from the Toolforge `replica.my.cnf` credentials file. The bot selects the replica schema from `config/wikis.yaml`, so `en.wikipedia` uses `enwiki_p`.

To work against another wiki, forward to its replica host and pass that wiki to the bot. If you keep multiple tunnels open, use a different local port for each and set `dbport` to the port for the wiki you are running. See the [Wiki Replicas SSH tunnel guide](https://wikitech.wikimedia.org/wiki/Help:Wiki_Replicas#Connecting_to_the_database_replicas_from_your_own_computer) for Toolforge access and credential details.

The tunnel carries the database connection. A report run with `--dry` still logs in to Wikipedia and reads live data while skipping wiki edits. With `bin/generateReport.php`, it prints the requested report wikitext and skips the index.

##### Pageviews authentication and pacing

- On Toolforge, set `pageviews_toolforge=true` in the deployment's private `config.ini` to disable the bot's Pageviews request pacing and concurrency cap. The bot still honors `Retry-After` when retrying. Local runs that use a Toolforge tunnel for database access still send Pageviews requests from the local machine.
- With the default configuration, the bot allows up to three Pageviews requests in flight and at most four attempts in any one-second window, including retries.
- On other hosts, set `pageviews_access_token` in `config.ini` to a Wikimedia OAuth 2.0 access token to allow up to ten attempts per second after the API accepts a bearer-authenticated request. An HTTP 401 keeps the client at the slower pace for the rest of the run. The bot password only authenticates the separate MediaWiki Action API client.

Pacing applies per bot process. Schedule one report process at a time when runs share an identity. Wikimedia also applies [API rate limits](https://www.mediawiki.org/wiki/Wikimedia_APIs/Rate_limits) based on the authenticated account.

##### How does the bot work?
* Fetches config from [on wiki config page](https://en.wikipedia.org/wiki/User:Community_Tech_bot/Popular_pages_config.json) (example for English Wikipedia).
* Runs on all projects listed in the config, compiling pageviews statistics for the previous month.
* Updates [the info page on wiki](https://en.wikipedia.org/wiki/User:Community_Tech_bot/Popular_pages) with the timestamp of page update.

##### App structure:
* **`bin/checkReports.php`**: Starting point for a new bot run. Gets config info for all projects not already updated for past month and then passes it to `ReportUpdater`.
* **`bin/generateReport.php`**: Script to manually regenerate a report for a single project.
* **`bin/generateIndex.php`**: Script for generating the index page.
* **`src/ReportUpdater.php`**: The file that actually updates projects.
* **`src/WikiRepository.php`**: Contains all helper functions for dealing with the API and Database (bit of a misnomer).
* **`src/PageviewsRepository.php`**: Contains all helper functions for dealing with the Pageviews API.
* **`src/Logger.php`**: Responsible for logging updates to the files in the `logs` directory.

##### Setting up a new wiki
* Make sure the translations for the language are in the /messages directory.
* Add the configuration for the project in `wikis.yaml`. This indicates where the WikiProjects configuration and index pages live.
* Add your WikiProjects configuration on the corresponding on-wiki JSON page.
* Add a new cron job for the wiki, such as `0 0 1 * * checkReports.php en.wikipedia`.
