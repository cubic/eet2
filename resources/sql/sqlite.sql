-- EET 2.0 client: storage of sales and audit trail of attempts (SQLite)

CREATE TABLE eet_sale (
	id INTEGER PRIMARY KEY AUTOINCREMENT,
	profile TEXT NOT NULL,
	reference TEXT DEFAULT NULL,
	state TEXT NOT NULL,
	eic TEXT DEFAULT NULL,
	delegating_eic TEXT DEFAULT NULL,
	multiple_taxpayers INTEGER NOT NULL DEFAULT 0,
	unit_id INTEGER NOT NULL,
	register_id TEXT NOT NULL,
	sequence_number TEXT NOT NULL,
	sale_time TEXT NOT NULL,
	deadline_at TEXT NOT NULL,
	total_amount INTEGER NOT NULL,
	prepaid_amount INTEGER DEFAULT NULL,
	redeemed_amount INTEGER DEFAULT NULL,
	attempts INTEGER NOT NULL DEFAULT 0,
	uncertain_attempts INTEGER NOT NULL DEFAULT 0,
	created_at TEXT NOT NULL,
	first_sent_at TEXT DEFAULT NULL,
	last_attempt_at TEXT DEFAULT NULL,
	next_attempt_at TEXT DEFAULT NULL,
	confirmed_at TEXT DEFAULT NULL,
	pok TEXT DEFAULT NULL,
	is_test INTEGER NOT NULL DEFAULT 0,
	last_error_code INTEGER DEFAULT NULL,
	last_error TEXT DEFAULT NULL,
	transaction_id TEXT DEFAULT NULL,
	warnings TEXT DEFAULT NULL
);

CREATE INDEX idx_eet_sale_due ON eet_sale (state, next_attempt_at);

CREATE INDEX idx_eet_sale_reference ON eet_sale (reference);

CREATE TABLE eet_attempt (
	id INTEGER PRIMARY KEY AUTOINCREMENT,
	sale_id INTEGER NOT NULL REFERENCES eet_sale (id) ON DELETE CASCADE,
	uuid TEXT NOT NULL,
	sent_at TEXT NOT NULL,
	first_attempt INTEGER NOT NULL,
	result TEXT NOT NULL,
	code INTEGER DEFAULT NULL,
	message TEXT DEFAULT NULL,
	transaction_id TEXT DEFAULT NULL,
	http_status INTEGER DEFAULT NULL,
	duration REAL DEFAULT NULL,
	request_xml TEXT DEFAULT NULL,
	response_xml TEXT DEFAULT NULL
);

CREATE INDEX idx_eet_attempt_sale ON eet_attempt (sale_id);

CREATE INDEX idx_eet_attempt_sent ON eet_attempt (sent_at);
