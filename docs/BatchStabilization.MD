# Batch stabilization

In case of the need to stabilize a large number of pages, it is possible to use the
`batchStabilize.php` script. It is located in the `maintenance` directory of the extension.

## Usage

### Specifying pages

Pass a file with one page title per line:

	php batchStabilize.php pages.txt

Or pipe the titles via stdin:

	printf 'Page1\nPage2\n' | php batchStabilize.php

Or specify a namespace:

	php batchStabilize.php --namespace={namespaceIndex or name}

A pages file and `--namespace` cannot be combined. If no input is given, the usage is printed.

### Specifying user

Specify user to generate the stabilization view and to act as the "approver".
Make sure the user has the `contentstabilization-stabilize` right (usually a `sysop` has that)

	php batchStabilize.php --user={username}

If no user is specified, generic `Maintenance script` user will be used

### Specifying comment

Specify a comment to be used for the stabilization log entry

	php batchStabilize.php --comment={comment}

If no comment is specified, a generic one will be used

### Output level

By default, script will only output how many pages it found, how many were successfully stabilized, and how many failed.
If you want more info, use the `--verbose` flag

	php batchStabilize.php --verbose

This will output reason for failure on each page that failed to stabilize
