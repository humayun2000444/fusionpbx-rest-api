-- Call Broadcast (campaigns): the table of the numbers, and our columns on FusionPBX's
-- v_call_broadcasts. BTCL and CCL have had them since 2026; they were made by hand and by
-- three scripts, and written down nowhere as a whole. A new server had FusionPBX's own 20
-- columns only, and every campaign action failed there.
--
-- Names, types and defaults as on both servers. Safe to run again, and it changes nothing
-- where everything is there already. Afterwards: bash deploy/fix-table-owner.sh --apply

ALTER TABLE v_call_broadcasts
    ADD COLUMN IF NOT EXISTS broadcast_pacing_mode        varchar(20)  DEFAULT 'power',
    ADD COLUMN IF NOT EXISTS broadcast_dial_ratio         numeric(4,2) DEFAULT 1.50,
    ADD COLUMN IF NOT EXISTS broadcast_max_abandon_rate   numeric(5,2) DEFAULT 3.00,
    ADD COLUMN IF NOT EXISTS broadcast_current_dial_ratio numeric(4,2) DEFAULT 1.50,
    ADD COLUMN IF NOT EXISTS broadcast_total_answered     integer      DEFAULT 0,
    ADD COLUMN IF NOT EXISTS broadcast_total_abandoned    integer      DEFAULT 0,
    ADD COLUMN IF NOT EXISTS broadcast_avg_talk_time      integer      DEFAULT 0,
    ADD COLUMN IF NOT EXISTS broadcast_schedule_enabled   boolean      DEFAULT false,
    ADD COLUMN IF NOT EXISTS broadcast_schedule_type      varchar(20)  DEFAULT 'one_time',
    ADD COLUMN IF NOT EXISTS broadcast_schedule_date      date,
    ADD COLUMN IF NOT EXISTS broadcast_schedule_time      time,
    ADD COLUMN IF NOT EXISTS broadcast_schedule_days      varchar(50),
    ADD COLUMN IF NOT EXISTS broadcast_schedule_end_date  date,
    ADD COLUMN IF NOT EXISTS broadcast_last_run           timestamp,
    ADD COLUMN IF NOT EXISTS broadcast_status             varchar(20)  DEFAULT 'idle',
    ADD COLUMN IF NOT EXISTS broadcast_retry_max          integer      DEFAULT 0,
    ADD COLUMN IF NOT EXISTS broadcast_retry_interval     integer      DEFAULT 300,
    ADD COLUMN IF NOT EXISTS broadcast_retry_enabled      varchar(8)   DEFAULT 'false',
    ADD COLUMN IF NOT EXISTS broadcast_retry_causes       text
        DEFAULT 'NO_ANSWER,ORIGINATOR_CANCEL,USER_BUSY,NO_USER_RESPONSE,CALL_REJECTED,NORMAL_TEMPORARY_FAILURE';

CREATE TABLE IF NOT EXISTS v_call_broadcast_leads (
    call_broadcast_lead_uuid uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    call_broadcast_uuid      uuid NOT NULL,
    domain_uuid              uuid NOT NULL,
    phone_number             varchar(32) NOT NULL,
    lead_status              varchar(32) DEFAULT 'pending',
    hangup_cause             varchar(128),
    attempts                 integer DEFAULT 0,
    max_attempts             integer DEFAULT 1,
    next_retry_at            timestamp,
    last_attempt_at          timestamp,
    call_duration            integer DEFAULT 0,
    billsec                  integer DEFAULT 0,
    xml_cdr_uuid             uuid,
    insert_date              timestamp DEFAULT now(),
    update_date              timestamp,
    call_uuid                uuid,
    abandoned                boolean DEFAULT false
);
CREATE INDEX IF NOT EXISTS idx_broadcast_leads_broadcast ON v_call_broadcast_leads (call_broadcast_uuid);
CREATE INDEX IF NOT EXISTS idx_broadcast_leads_domain    ON v_call_broadcast_leads (domain_uuid);
CREATE INDEX IF NOT EXISTS idx_broadcast_leads_phone     ON v_call_broadcast_leads (call_broadcast_uuid, phone_number);
CREATE INDEX IF NOT EXISTS idx_broadcast_leads_status    ON v_call_broadcast_leads (lead_status);
CREATE INDEX IF NOT EXISTS idx_broadcast_leads_retry     ON v_call_broadcast_leads (lead_status, next_retry_at)
    WHERE lead_status = 'retry_pending';
