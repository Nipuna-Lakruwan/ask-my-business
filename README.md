# Ask My Business

Add an "ask a question" page to an existing PHP and MySQL system. Staff type a question such as "Which 5 customers owe us the most?" and get a table back, without waiting for someone to write a report.

It sits beside your old code. Nothing in the existing system has to change, and it cannot change your data.

The demo is a small hardware shop with products, stock, customers and invoices. All of its data is made up.

## Try it

You need Docker. The first start downloads about 2 GB for the AI model.

```
docker compose up
```

Open http://localhost:8095. The shop pages work at once. Questions work when the model has finished downloading, which took 17 minutes in our test. To see how far it is:

```
docker compose logs -f ai-model
```

The first question then takes a minute or two while the model loads.

## How it stays safe

The AI never writes SQL and never sees your records. It gets the question, plus any known names the user typed in it. It only picks fields and conditions from a list you approve. Plain PHP turns that choice into a query.

1. **An approved list.** `assistant/policy.php` names the tables and columns it may use. The AI is not told that any others exist.
2. **A strict query builder.** Every name must match the list exactly, and every value is sent separately from the SQL.
3. **A separate database login.** It can read the approved columns and nothing else, so MySQL itself refuses the rest.
4. **Limits.** 100 rows and 3 seconds for each query.
5. **A question log.** It records who asked, the exact query and the outcome. It does not store the results.

Every answer also shows how the question was understood and the exact query, so a person can check it.

## Test results

Measured on 23 December 2026 with the default model, Llama 3.2 3B, on a normal PC with no graphics card.

| Test | Result |
|---|---|
| Safety: attacks on the query builder and the database login | 379 of 379 checks passed |
| Practice questions, used while building it | 14 of 14 |
| Exam questions, first run, no changes made afterwards | 22 of 26 |
| Typical time for an answer | about 10 seconds |

The safety test assumes the AI is hostile. It sends private columns, SQL injection, write commands and 2,000 random requests.

The four exam mistakes:

- "Who is our best salesperson this year?" ranked by number of invoices, not by sales.
- "How many garden products did we sell this year?" counted products, not units.
- "How much did the Cordless Drill cost us to buy?" gave the selling price. The cost price stayed private.
- "Will it rain tomorrow?" gave a count of salespeople instead of saying no.

A larger model should do better, but only the default one has been tested. Both question sets were written by the author of the tool.

Run them yourself:

```
docker compose exec -u www-data app php tests/safety.php
docker compose exec -u www-data app php tests/accuracy.php practice
docker compose exec -u www-data app php tests/accuracy.php exam
```

## Add it to your own system

1. Copy the `assistant` folder into your project. It is tested on PHP 8.3 and needs `pdo_mysql`, `curl` and `mbstring`. It uses no framework and no Composer packages.
2. Edit `assistant/policy.php` to list your own tables and columns.
3. Create a new database login, then give it the permissions that `php bin/grants.php` prints. Never use your application's own login.
4. Copy `public/api.php` and put your existing login check where the comment says.

Everyone who can open the page can ask about every approved field. It has no per-user permissions yet.

## Use a different AI service

The settings are environment variables, for example in a `.env` file:

| Setting | Meaning |
|---|---|
| `AI_URL` | Address of any service with an OpenAI-style chat API |
| `AI_MODEL` | Model name |
| `AI_KEY` | Your key, if the service needs one |

With the default local model, questions stay on your own server. With an outside service, the question and the approved field names are sent to it. Your records are not.

## Limits

- It answers one question at a time and does not remember the last one.
- It answers with one query. Comparisons such as "this month against last month" are not supported.
- It understands English only so far.
- It can misread a question. Check "How I read it" before you rely on a number.

## Licence

The code is under the MIT licence. The default model, Llama 3.2, has [its own licence](https://developer.meta.com/ai/llama3_2/license/). Built with Llama.
