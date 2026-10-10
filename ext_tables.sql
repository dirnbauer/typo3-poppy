CREATE TABLE tx_poppy_state (
    id varchar(64) DEFAULT '' NOT NULL,
    data mediumtext,
    expires int unsigned DEFAULT 0 NOT NULL,
    hits int unsigned DEFAULT 0 NOT NULL,
    PRIMARY KEY (id),
    KEY expires (expires)
);
