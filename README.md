# allowance-ledger
This is a very simple script that I use for keeping track of day-to-day transactions.  I use a seperate spreadsheet for my budget where this money is a single line item. It might now work for everyone, but it does for me :)

# Setup
This repo relies on adamtomecek's Template manager, a bare-bones but solid templating engine. Bootstrap 5 and Bootstrap Icons are loaded from CDN so no local installation is needed. Here's how to set it up:

1. Clone this repo and `cd` into that directory
2. Clone the template manager code
3. Import ledger schema into your database engine
4. Create .env (described below)

```
#2
git clone git@github.com:thejart/Template.git templateManager
#3
mysql -uUSER -p DATABASE < mysql-schemal.sql
```

.env contains the username, password, database, and table to your local mysql server, newline delimited like:
```
username
password
database
table
```

I suggest chown'ing the file root:www-data (or whatever user apache runs as on your system) and chmod'ing it 640 for some semblance of security.
```
sudo chown root:www-data .env
sudo chmod 640 .env
```

Once all of that is in place, you'll have a blank slate for keeping track of your transactions. (Hint: start by adding money)

# Bank reconciliation
The Reconcile tab keeps a definitive list of posted transactions from the credit union's CSV export and lets you link each one, 1:1, to the ledger entry it belongs to. Matching never clears anything; it just marks the ledger entry with a bank icon so you know it's safe to clear.

## Setup
Run the migration once. It converts the ledger table to InnoDB (needed for the foreign key) and creates `bank_transaction`. If your ledger table isn't called `ledger`, edit the two references in the file first.
```
mysql -uUSER -p DATABASE < migrations/001-bank-transaction.sql
```
To use a different name for the bank table, add it as an optional 5th line in .env.

## Importing
Download the transaction CSV from Delta Community's online banking and either upload it on the Reconcile tab, or import it from the command line (or cron, pointed at a drop folder):
```
php bin/import-bank-csv.php ~/Downloads/export.csv
php bin/import-bank-csv.php --archive=/srv/bank/done /srv/bank/inbox
```
Overlapping exports are fine: every transaction gets its own uid, and ones already stored are skipped.

## Reconciling
Each posted transaction shows up to three suggested ledger entries, scored on amount, date (card purchases use the swipe date from the memo) and description. Click one, or use the keyboard: `j`/`k` move, `Enter` or `1`-`3` pick, `o` searches other ledger entries, `d` dismisses (transfers, fees, interest... things that aren't in the ledger), `u` undoes. "Accept N confident matches" takes every unambiguous suggestion at once.
