#
# Conversions in progress and finished ones (kept 30 days). Not a TCA table: only this extension
# reads and writes it.
#
CREATE TABLE tx_converterstudio_job (
    uid int(11) unsigned NOT NULL auto_increment,
    crdate int(11) unsigned DEFAULT '0' NOT NULL,
    tstamp int(11) unsigned DEFAULT '0' NOT NULL,
    be_user int(11) unsigned DEFAULT '0' NOT NULL,
    trigger_type varchar(16) DEFAULT '' NOT NULL,
    mode varchar(16) DEFAULT '' NOT NULL,
    status varchar(16) DEFAULT '' NOT NULL,
    file_uid int(11) unsigned DEFAULT '0' NOT NULL,
    file_name varchar(255) DEFAULT '' NOT NULL,
    target_format varchar(16) DEFAULT '' NOT NULL,
    options text,
    max_credits int(11) DEFAULT '0' NOT NULL,
    upload_id varchar(64) DEFAULT '' NOT NULL,
    upload_query varchar(255) DEFAULT '' NOT NULL,
    upload_offset bigint(20) unsigned DEFAULT '0' NOT NULL,
    upload_size bigint(20) unsigned DEFAULT '0' NOT NULL,
    conversion_id varchar(64) DEFAULT '' NOT NULL,
    credits int(11) DEFAULT '0' NOT NULL,
    result_file_uid int(11) unsigned DEFAULT '0' NOT NULL,
    error_code varchar(64) DEFAULT '' NOT NULL,
    error_message varchar(1024) DEFAULT '' NOT NULL,
    attempts int(11) unsigned DEFAULT '0' NOT NULL,
    restarts int(11) unsigned DEFAULT '0' NOT NULL,
    next_attempt int(11) unsigned DEFAULT '0' NOT NULL,
    locked_until int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    KEY status (status, next_attempt),
    KEY file (file_uid)
);
