-- CHIM release baseline: tables. Keep immutable after release.

CREATE TABLE core_api_badge (
    id integer NOT NULL,
    label text NOT NULL,
    api_key text NOT NULL,
    shared_key_id uuid,
    shared_provider text,
    revision integer DEFAULT 0 NOT NULL,
    CONSTRAINT core_api_badge_shared_pair CHECK (((shared_key_id IS NULL) = (shared_provider IS NULL)))
);

-- next
CREATE TABLE core_action (
    action_id text NOT NULL,
    owner text DEFAULT 'core'::text NOT NULL,
    label text NOT NULL,
    summary text NOT NULL,
    description text NOT NULL,
    return_message text DEFAULT ''::text NOT NULL,
    category text NOT NULL,
    enabled boolean NOT NULL,
    confirmation text,
    cooldown_seconds integer,
    policy jsonb DEFAULT '{}'::jsonb NOT NULL,
    settings jsonb DEFAULT '{}'::jsonb NOT NULL,
    defaults_hash text NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_action_action CHECK ((action_id ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'::text)),
    CONSTRAINT core_action_confirmation CHECK (((confirmation IS NULL) OR (confirmation = ANY (ARRAY['none'::text, 'ask'::text])))),
    CONSTRAINT core_action_cooldown CHECK (((cooldown_seconds IS NULL) OR (cooldown_seconds >= 0))),
    CONSTRAINT core_action_owner CHECK ((owner = 'core'::text)),
    CONSTRAINT core_action_policy CHECK (((jsonb_typeof(policy) = 'object'::text) AND (octet_length((policy)::text) <= 8000))),
    CONSTRAINT core_action_settings CHECK (((jsonb_typeof(settings) = 'object'::text) AND (octet_length((settings)::text) <= 4000)))
);

-- next
CREATE TABLE core_action_custom (
    owner text NOT NULL,
    action_id text NOT NULL,
    revision bigint DEFAULT 0 NOT NULL,
    overrides jsonb DEFAULT '{}'::jsonb NOT NULL,
    policy jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_action_custom_action CHECK ((action_id ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'::text)),
    CONSTRAINT core_action_custom_overrides CHECK (((jsonb_typeof(overrides) = 'object'::text) AND (octet_length((overrides)::text) <= 4000))),
    CONSTRAINT core_action_custom_owner CHECK (((owner ~ '^[a-z][a-z0-9_]{0,31}$'::text) OR ((char_length(owner) <= 64) AND (owner ~ '^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$'::text)))),
    CONSTRAINT core_action_custom_policy CHECK (((jsonb_typeof(policy) = 'object'::text) AND (octet_length((policy)::text) <= 8000))),
    CONSTRAINT core_action_custom_revision CHECK ((revision >= 0))
);

-- next
CREATE TABLE core_action_offer_capture (
    id bigint NOT NULL,
    request_id text NOT NULL,
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    owner_rid text NOT NULL,
    character_id integer NOT NULL,
    surface text NOT NULL,
    offers jsonb NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    unfulfilled_intent text,
    CONSTRAINT core_action_offer_capture_character CHECK (((character_id >= 1) AND (character_id <= 2147483647))),
    CONSTRAINT core_action_offer_capture_offers CHECK (((jsonb_typeof(offers) = 'object'::text) AND (char_length((offers)::text) <= 8192) AND (jsonb_typeof((offers -> 'actions'::text)) = 'array'::text) AND (jsonb_typeof((offers -> 'modes'::text)) = 'array'::text))),
    CONSTRAINT core_action_offer_capture_owner CHECK ((owner_rid ~ '^[0-9A-F]{8}$'::text)),
    CONSTRAINT core_action_offer_capture_surface CHECK ((surface = ANY (ARRAY['dialogue_single'::text, 'dialogue_two_step'::text, 'director_single'::text, 'director_multi'::text, 'rechat'::text]))),
    CONSTRAINT core_action_offer_capture_unfulfilled CHECK (((unfulfilled_intent IS NULL) OR ((char_length(unfulfilled_intent) >= 1) AND (char_length(unfulfilled_intent) <= 160))))
);

-- next
CREATE SEQUENCE core_action_offer_capture_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_action_offer_capture_id_seq OWNED BY core_action_offer_capture.id;

-- next
CREATE TABLE core_action_receipt (
    action_message_id bigint NOT NULL,
    origin_request_id text NOT NULL,
    chain_id uuid NOT NULL,
    session_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    owner_rid text NOT NULL,
    character_id integer,
    action text NOT NULL,
    outcome text NOT NULL,
    reason text,
    created_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_action_receipt_action_format CHECK ((action ~ '^[a-z][a-z0-9_]{0,63}$'::text)),
    CONSTRAINT core_action_receipt_character CHECK ((((character_id IS NOT NULL) AND ((character_id >= 1) AND (character_id <= 2147483647))) OR ((character_id IS NULL) AND (action = ANY (ARRAY['narrator_spawn_item'::text, 'narrator_give_gold'::text, 'narrator_teleport'::text, 'narrator_teleport_npc'::text, 'narrator_spawn_npc'::text]))))),
    CONSTRAINT core_action_receipt_outcome CHECK ((outcome = ANY (ARRAY['applied'::text, 'refused'::text, 'cancelled'::text, 'expired'::text, 'failed'::text, 'unknown'::text]))),
    CONSTRAINT core_action_receipt_owner CHECK ((owner_rid ~ '^[0-9A-F]{8}$'::text)),
    CONSTRAINT core_action_receipt_reason CHECK (((reason IS NULL) OR (reason ~ '^[a-z][a-z0-9_]{0,31}$'::text)))
);

-- next
CREATE TABLE core_ai_quest (
    quest_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    latest_revision integer NOT NULL,
    create_request_id uuid NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_ai_quest_latest_revision CHECK ((latest_revision > 0))
);

-- next
CREATE TABLE core_ai_quest_activation (
    playthrough_id uuid NOT NULL,
    quest_id uuid NOT NULL,
    revision integer NOT NULL,
    activated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_ai_quest_asset_sync (
    playthrough_id uuid NOT NULL,
    unit character varying(64) NOT NULL,
    signature character(40) NOT NULL,
    synced_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_ai_quest_definition (
    playthrough_id uuid NOT NULL,
    quest_id uuid NOT NULL,
    revision integer NOT NULL,
    definition jsonb NOT NULL,
    character_ids integer[] NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_ai_quest_definition_characters CHECK ((((cardinality(character_ids) >= 1) AND (cardinality(character_ids) <= 8)) AND (array_position(character_ids, NULL::integer) IS NULL))),
    CONSTRAINT core_ai_quest_definition_object CHECK ((jsonb_typeof(definition) = 'object'::text)),
    CONSTRAINT core_ai_quest_definition_revision CHECK ((revision > 0))
);

-- next
CREATE SEQUENCE core_api_badge_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_api_badge_id_seq OWNED BY core_api_badge.id;

-- next
CREATE TABLE core_assistant_audit (
    id bigint NOT NULL,
    at timestamp with time zone DEFAULT now() NOT NULL,
    surface text NOT NULL,
    actor text NOT NULL,
    event text NOT NULL,
    kind text,
    target text,
    outcome text,
    CONSTRAINT core_assistant_audit_actor CHECK (((char_length(actor) >= 1) AND (char_length(actor) <= 80))),
    CONSTRAINT core_assistant_audit_event CHECK (((char_length(event) >= 1) AND (char_length(event) <= 40))),
    CONSTRAINT core_assistant_audit_outcome CHECK (((outcome IS NULL) OR (char_length(outcome) <= 40))),
    CONSTRAINT core_assistant_audit_surface CHECK ((surface = ANY (ARRAY['web'::text, 'game'::text]))),
    CONSTRAINT core_assistant_audit_target CHECK (((target IS NULL) OR (char_length(target) <= 120)))
);

-- next
CREATE SEQUENCE core_assistant_audit_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_assistant_audit_id_seq OWNED BY core_assistant_audit.id;

-- next
CREATE TABLE core_assistant_conversation (
    id uuid NOT NULL,
    surface text NOT NULL,
    playthrough_id uuid,
    title text DEFAULT ''::text NOT NULL,
    archived boolean DEFAULT false NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    core_conversation_id uuid,
    CONSTRAINT core_assistant_conversation_surface CHECK ((surface = ANY (ARRAY['web'::text, 'game'::text]))),
    CONSTRAINT core_assistant_conversation_title CHECK ((char_length(title) <= 120))
);

-- next
CREATE TABLE core_assistant_message (
    id bigint NOT NULL,
    conversation_id uuid NOT NULL,
    turn_id uuid,
    role text NOT NULL,
    text text NOT NULL,
    data jsonb,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT core_assistant_message_role CHECK ((role = ANY (ARRAY['user'::text, 'assistant'::text, 'tool'::text, 'proposal'::text, 'result'::text]))),
    CONSTRAINT core_assistant_message_text CHECK ((char_length(text) <= 16000))
);

-- next
CREATE SEQUENCE core_assistant_message_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_assistant_message_id_seq OWNED BY core_assistant_message.id;

-- next
CREATE TABLE core_assistant_turn (
    id uuid NOT NULL,
    conversation_id uuid NOT NULL,
    operation_id uuid,
    session_id uuid,
    source text NOT NULL,
    state text NOT NULL,
    error text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    finished_at timestamp with time zone,
    core_request_id uuid,
    data jsonb,
    CONSTRAINT core_assistant_turn_source CHECK ((source = ANY (ARRAY['web'::text, 'typed'::text, 'ptt'::text]))),
    CONSTRAINT core_assistant_turn_state CHECK ((state = ANY (ARRAY['queued'::text, 'running'::text, 'completed'::text, 'failed'::text, 'cancelled'::text])))
);

-- next
CREATE TABLE core_bard_song (
    id integer NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    performer text NOT NULL,
    title text NOT NULL,
    lyrics text NOT NULL,
    location text NOT NULL,
    provider text NOT NULL,
    model text NOT NULL,
    voice text NOT NULL,
    recording_key text NOT NULL,
    repertoire text NOT NULL,
    duration_ms integer NOT NULL,
    favourite boolean DEFAULT false NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    last_requested_at timestamp with time zone DEFAULT now() NOT NULL,
    audio bytea NOT NULL,
    gamets bigint,
    CONSTRAINT core_bard_song_audio_check CHECK (((octet_length(audio) >= 144000) AND (octet_length(audio) <= 9000000)))
);

-- next
CREATE SEQUENCE core_bard_song_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bard_song_id_seq OWNED BY core_bard_song.id;

-- next
CREATE TABLE core_bgl_conversation (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    character_id integer NOT NULL,
    partner_character_id integer,
    partner_name text NOT NULL,
    partner_plugin text,
    partner_refid text,
    location_id bigint,
    kind text NOT NULL,
    ledger_id bigint,
    lines jsonb NOT NULL,
    summary text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_bgl_conversation_kind_check CHECK ((kind = ANY (ARRAY['stay'::text, 'trade'::text])))
);

-- next
CREATE SEQUENCE core_bgl_conversation_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bgl_conversation_id_seq OWNED BY core_bgl_conversation.id;

-- next
CREATE TABLE core_bgl_encounter (
    encounter_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    encounter_key uuid NOT NULL,
    gamets bigint NOT NULL,
    state character varying(16) NOT NULL,
    initiator_character_id integer NOT NULL,
    target_character_id integer NOT NULL,
    planned_result character varying(16) NOT NULL,
    planned_winning_side character varying(16) NOT NULL,
    result character varying(16),
    winning_side character varying(16),
    loot_status character varying(16) NOT NULL,
    outcome_operation_id uuid NOT NULL,
    loot_operation_id uuid,
    expected_transition character varying(32),
    bound_session uuid,
    dispatch_session uuid,
    CONSTRAINT core_bgl_encounter_dispatch_check CHECK ((((state)::text = ANY ((ARRAY['applying'::character varying, 'applied'::character varying, 'loot_pending'::character varying, 'complete'::character varying])::text[])) = (dispatch_session IS NOT NULL))),
    CONSTRAINT core_bgl_encounter_expected_transition_check CHECK (((expected_transition)::text = ANY ((ARRAY['resolve'::character varying, 'dispatch_outcome'::character varying, 'apply_outcome'::character varying, 'apply_loot'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_gamets_check CHECK ((gamets >= 0)),
    CONSTRAINT core_bgl_encounter_gate_check CHECK (((((state)::text = 'pending'::text) AND ((expected_transition)::text = 'resolve'::text)) OR (((state)::text = 'resolving'::text) AND ((expected_transition)::text = 'dispatch_outcome'::text)) OR (((state)::text = 'applying'::text) AND ((expected_transition)::text = 'apply_outcome'::text)) OR (((state)::text = 'loot_pending'::text) AND ((expected_transition)::text = 'apply_loot'::text)) OR (((state)::text = ANY ((ARRAY['applied'::character varying, 'complete'::character varying, 'failed'::character varying])::text[])) AND (expected_transition IS NULL)))),
    CONSTRAINT core_bgl_encounter_initiator_character_id_check CHECK ((initiator_character_id > 0)),
    CONSTRAINT core_bgl_encounter_loot_check CHECK (((((state)::text = ANY ((ARRAY['pending'::character varying, 'resolving'::character varying, 'applying'::character varying, 'failed'::character varying])::text[])) AND ((loot_status)::text = 'locked'::text)) OR (((state)::text = 'applied'::text) AND ((loot_status)::text = ANY ((ARRAY['available'::character varying, 'not_available'::character varying])::text[]))) OR (((state)::text = 'loot_pending'::text) AND ((loot_status)::text = 'reserved'::text)) OR (((state)::text = 'complete'::text) AND ((loot_status)::text = 'complete'::text)))),
    CONSTRAINT core_bgl_encounter_loot_operation_check CHECK ((((state)::text <> ALL ((ARRAY['loot_pending'::character varying, 'complete'::character varying])::text[])) OR (loot_operation_id IS NOT NULL))),
    CONSTRAINT core_bgl_encounter_loot_status_check CHECK (((loot_status)::text = ANY ((ARRAY['locked'::character varying, 'available'::character varying, 'reserved'::character varying, 'not_available'::character varying, 'complete'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_pair CHECK ((initiator_character_id <> target_character_id)),
    CONSTRAINT core_bgl_encounter_planned_result_check CHECK (((planned_result)::text = ANY ((ARRAY['victory'::character varying, 'draw'::character varying, 'interrupted'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_planned_winning_side_check CHECK (((planned_winning_side)::text = ANY ((ARRAY['aggressor'::character varying, 'defender'::character varying, 'none'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_result_check CHECK (((result)::text = ANY ((ARRAY['victory'::character varying, 'draw'::character varying, 'interrupted'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_result_state_check CHECK ((((result IS NULL) AND (winning_side IS NULL) AND ((state)::text = ANY ((ARRAY['pending'::character varying, 'resolving'::character varying, 'applying'::character varying, 'failed'::character varying])::text[]))) OR ((result IS NOT NULL) AND (winning_side IS NOT NULL) AND ((result)::text = (planned_result)::text) AND ((winning_side)::text = (planned_winning_side)::text) AND ((state)::text = ANY ((ARRAY['applied'::character varying, 'loot_pending'::character varying, 'complete'::character varying])::text[]))))),
    CONSTRAINT core_bgl_encounter_session_check CHECK ((((state)::text = ANY ((ARRAY['pending'::character varying, 'resolving'::character varying, 'applying'::character varying, 'loot_pending'::character varying])::text[])) = (bound_session IS NOT NULL))),
    CONSTRAINT core_bgl_encounter_state_check CHECK (((state)::text = ANY ((ARRAY['pending'::character varying, 'resolving'::character varying, 'applying'::character varying, 'applied'::character varying, 'loot_pending'::character varying, 'complete'::character varying, 'failed'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_target_character_id_check CHECK ((target_character_id > 0)),
    CONSTRAINT core_bgl_encounter_winning_side_check CHECK (((winning_side)::text = ANY ((ARRAY['aggressor'::character varying, 'defender'::character varying, 'none'::character varying])::text[])))
);

-- next
ALTER TABLE core_bgl_encounter ALTER COLUMN encounter_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_bgl_encounter_encounter_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_bgl_encounter_hold (
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    encounter_id bigint NOT NULL,
    hold character varying(8) NOT NULL,
    CONSTRAINT core_bgl_encounter_hold_character_id_check CHECK ((character_id > 0)),
    CONSTRAINT core_bgl_encounter_hold_hold_check CHECK (((hold)::text = ANY ((ARRAY['outcome'::character varying, 'loot'::character varying])::text[])))
);

-- next
CREATE TABLE core_bgl_encounter_loot (
    loot_id bigint NOT NULL,
    encounter_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    operation_id uuid NOT NULL,
    source_character_id integer NOT NULL,
    recipient_character_id integer NOT NULL,
    item_key character varying(137) NOT NULL,
    requested_count integer NOT NULL,
    applied_count integer NOT NULL,
    status character varying(16) NOT NULL,
    CONSTRAINT core_bgl_encounter_loot_check1 CHECK (((applied_count >= 0) AND (applied_count <= requested_count))),
    CONSTRAINT core_bgl_encounter_loot_count_check CHECK (((((status)::text = 'pending'::text) AND (applied_count = 0)) OR (((status)::text = 'applied'::text) AND (applied_count = requested_count)) OR (((status)::text = 'failed'::text) AND (applied_count = 0)))),
    CONSTRAINT core_bgl_encounter_loot_gamets_check CHECK ((gamets >= 0)),
    CONSTRAINT core_bgl_encounter_loot_item_key_check CHECK (((item_key)::text ~ '^([0-9a-f]{1,8}|[^:]{1,124}[.](esm|esp|esl):00[0-9a-f]{6})$'::text)),
    CONSTRAINT core_bgl_encounter_loot_recipient_character_id_check CHECK ((recipient_character_id > 0)),
    CONSTRAINT core_bgl_encounter_loot_requested_count_check CHECK (((requested_count >= 1) AND (requested_count <= 999))),
    CONSTRAINT core_bgl_encounter_loot_source_character_id_check CHECK ((source_character_id > 0)),
    CONSTRAINT core_bgl_encounter_loot_status_check1 CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'applied'::character varying, 'failed'::character varying])::text[])))
);

-- next
ALTER TABLE core_bgl_encounter_loot ALTER COLUMN loot_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_bgl_encounter_loot_loot_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_bgl_encounter_participant (
    participant_id bigint NOT NULL,
    encounter_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    side character varying(16) NOT NULL,
    intended_outcome character varying(32) NOT NULL,
    applied_outcome character varying(32),
    CONSTRAINT core_bgl_encounter_participant_applied_outcome_check CHECK (((applied_outcome)::text = ANY ((ARRAY['unhurt'::character varying, 'minor_wound'::character varying, 'serious_wound'::character varying, 'incapacitated'::character varying, 'surrendered'::character varying, 'escaped'::character varying, 'dead'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_participant_character_id_check CHECK ((character_id > 0)),
    CONSTRAINT core_bgl_encounter_participant_intended_outcome_check CHECK (((intended_outcome)::text = ANY ((ARRAY['unhurt'::character varying, 'minor_wound'::character varying, 'serious_wound'::character varying, 'incapacitated'::character varying, 'surrendered'::character varying, 'escaped'::character varying, 'dead'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_participant_side_check CHECK (((side)::text = ANY ((ARRAY['aggressor'::character varying, 'defender'::character varying])::text[])))
);

-- next
ALTER TABLE core_bgl_encounter_participant ALTER COLUMN participant_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_bgl_encounter_participant_participant_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_bgl_encounter_receipt (
    receipt_id bigint NOT NULL,
    encounter_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    session_id uuid NOT NULL,
    operation_id uuid NOT NULL,
    kind character varying(8) NOT NULL,
    subject_key character varying(160) NOT NULL,
    status character varying(16) NOT NULL,
    detail character varying(32) NOT NULL,
    CONSTRAINT core_bgl_encounter_receipt_gamets_check CHECK ((gamets >= 0)),
    CONSTRAINT core_bgl_encounter_receipt_kind_check CHECK (((kind)::text = ANY ((ARRAY['outcome'::character varying, 'loot'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_receipt_status_check CHECK (((status)::text = ANY ((ARRAY['applied'::character varying, 'failed'::character varying, 'partial'::character varying, 'unknown'::character varying])::text[])))
);

-- next
ALTER TABLE core_bgl_encounter_receipt ALTER COLUMN receipt_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_bgl_encounter_receipt_receipt_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_bgl_encounter_transition (
    transition_id bigint NOT NULL,
    encounter_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    session_id uuid NOT NULL,
    operation_id uuid NOT NULL,
    gate character varying(32) NOT NULL,
    payload jsonb DEFAULT '{}'::jsonb NOT NULL,
    CONSTRAINT core_bgl_encounter_transition_gamets_check CHECK ((gamets >= 0)),
    CONSTRAINT core_bgl_encounter_transition_gate_check CHECK (((gate)::text = ANY ((ARRAY['reserve_outcome'::character varying, 'resolve'::character varying, 'dispatch_outcome'::character varying, 'apply_outcome'::character varying, 'fail_outcome'::character varying, 'release_outcome'::character varying, 'reserve_loot'::character varying, 'apply_loot'::character varying, 'fail_loot'::character varying, 'release_loot'::character varying, 'decline_loot'::character varying, 'stop_loot'::character varying])::text[]))),
    CONSTRAINT core_bgl_encounter_transition_payload_check CHECK (((jsonb_typeof(payload) = 'object'::text) AND (octet_length((payload)::text) <= 4000)))
);

-- next
ALTER TABLE core_bgl_encounter_transition ALTER COLUMN transition_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_bgl_encounter_transition_transition_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_bgl_history (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    gamets bigint NOT NULL,
    action text NOT NULL,
    args jsonb DEFAULT '{}'::jsonb NOT NULL,
    reason text,
    status text NOT NULL,
    rejection_reason text,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_bgl_history_status_check CHECK ((status = ANY (ARRAY['proposed'::text, 'rejected'::text, 'executed'::text, 'failed'::text])))
);

-- next
CREATE SEQUENCE core_bgl_history_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bgl_history_id_seq OWNED BY core_bgl_history.id;

-- next
CREATE TABLE core_bgl_item_price (
    playthrough_id uuid NOT NULL,
    plugin text NOT NULL,
    baseid text NOT NULL,
    name text NOT NULL,
    value integer NOT NULL,
    gamets bigint NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_bgl_ledger (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    gamets bigint NOT NULL,
    run_id bigint,
    action text NOT NULL,
    status text NOT NULL,
    counterpart text DEFAULT 'market'::text NOT NULL,
    item_name text,
    item_rid text,
    count integer,
    unit_price integer,
    gold_delta integer DEFAULT 0 NOT NULL,
    gold_before integer,
    item_count_before integer,
    reason text,
    refusal text,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    merchant_character_id integer,
    transfer jsonb,
    CONSTRAINT core_bgl_ledger_action_check CHECK ((action = ANY (ARRAY['work'::text, 'sell'::text, 'buy'::text, 'unknown'::text]))),
    CONSTRAINT core_bgl_ledger_status_check CHECK ((status = ANY (ARRAY['simulated'::text, 'refused'::text, 'proposed'::text, 'executed'::text, 'failed'::text, 'uncertain'::text])))
);

-- next
CREATE SEQUENCE core_bgl_ledger_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bgl_ledger_id_seq OWNED BY core_bgl_ledger.id;

-- next
CREATE TABLE core_bgl_letter (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    author_character_id integer,
    recipient_character_id integer,
    title text NOT NULL,
    body text NOT NULL,
    delivery text DEFAULT 'stored'::text NOT NULL,
    run_id bigint,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    in_reply_to bigint,
    fee integer DEFAULT 0 NOT NULL,
    CONSTRAINT core_bgl_letter_delivery_check CHECK ((delivery = ANY (ARRAY['stored'::text, 'delivered'::text, 'read'::text]))),
    CONSTRAINT core_bgl_letter_people_check CHECK (((author_character_id IS NOT NULL) OR (recipient_character_id IS NOT NULL)))
);

-- next
CREATE TABLE core_bgl_letter_courier_receipt (
    letter_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    gamets bigint NOT NULL,
    state text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_bgl_letter_courier_receipt_gamets_check CHECK ((gamets >= 0)),
    CONSTRAINT core_bgl_letter_courier_receipt_state_check CHECK ((state = ANY (ARRAY['queued'::text, 'delivered'::text, 'requested'::text, 'collected'::text, 'received'::text, 'read'::text, 'discussed'::text])))
);

-- next
CREATE SEQUENCE core_bgl_letter_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bgl_letter_id_seq OWNED BY core_bgl_letter.id;

-- next
CREATE TABLE core_bgl_merchant (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    plugin text NOT NULL,
    refid text NOT NULL,
    name text NOT NULL,
    character_id integer,
    location_id bigint,
    faction_name text,
    hours_start integer,
    hours_end integer,
    buys_stolen boolean DEFAULT false NOT NULL,
    buys_non_stolen boolean DEFAULT true NOT NULL,
    goods jsonb,
    gold integer,
    goods_gamets bigint,
    listed_at timestamp(6) with time zone,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE SEQUENCE core_bgl_merchant_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bgl_merchant_id_seq OWNED BY core_bgl_merchant.id;

-- next
CREATE TABLE core_bgl_nav_graph (
    signature character varying(16) NOT NULL,
    plugins jsonb DEFAULT '[]'::jsonb NOT NULL,
    frames jsonb DEFAULT '[]'::jsonb NOT NULL,
    graph text NOT NULL,
    node_count integer NOT NULL,
    edge_count integer NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    last_seen_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_bgl_nav_graph_signature_check CHECK (((signature)::text ~ '^[0-9a-f]{16}$'::text))
);

-- next
CREATE TABLE core_bgl_nav_route (
    signature character varying(16) NOT NULL,
    from_location_id bigint NOT NULL,
    to_location_id bigint NOT NULL,
    ends jsonb DEFAULT '[]'::jsonb NOT NULL,
    length double precision,
    points jsonb,
    created_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_bgl_position (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    gamets bigint NOT NULL,
    source text NOT NULL,
    loaded boolean DEFAULT false NOT NULL,
    interior boolean DEFAULT false NOT NULL,
    worldspace_plugin text,
    worldspace_baseid text,
    cell_plugin text,
    cell_baseid text,
    x double precision NOT NULL,
    y double precision NOT NULL,
    z double precision NOT NULL,
    reported_location_plugin text,
    reported_location_baseid text,
    package jsonb,
    location_id bigint,
    map_worldspace_id bigint,
    map_x double precision,
    map_y double precision,
    confidence text DEFAULT 'none'::text NOT NULL,
    flag text,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_bgl_position_confidence_check CHECK ((confidence = ANY (ARRAY['reported'::text, 'near'::text, 'none'::text]))),
    CONSTRAINT core_bgl_position_source_check CHECK ((source = ANY (ARRAY['package'::text, 'request'::text, 'rpc'::text, 'predicted'::text])))
);

-- next
CREATE SEQUENCE core_bgl_position_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bgl_position_id_seq OWNED BY core_bgl_position.id;

-- next
CREATE TABLE core_bgl_run (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    gamets bigint NOT NULL,
    slot bigint NOT NULL,
    mode text NOT NULL,
    trigger text NOT NULL,
    status text NOT NULL,
    thought text,
    error text,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_bgl_run_mode_check CHECK ((mode = ANY (ARRAY['standard'::text, 'daily'::text]))),
    CONSTRAINT core_bgl_run_status_check CHECK ((status = ANY (ARRAY['done'::text, 'invalid'::text]))),
    CONSTRAINT core_bgl_run_trigger_check CHECK ((trigger = ANY (ARRAY['schedule'::text, 'manual'::text])))
);

-- next
CREATE SEQUENCE core_bgl_run_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bgl_run_id_seq OWNED BY core_bgl_run.id;

-- next
CREATE TABLE core_bgl_task (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    gamets bigint NOT NULL,
    kind text NOT NULL,
    args jsonb DEFAULT '{}'::jsonb NOT NULL,
    state text DEFAULT 'pending'::text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    done_at timestamp(6) with time zone,
    CONSTRAINT core_bgl_task_kind_check CHECK ((kind = ANY (ARRAY['manual_run'::text, 'order'::text, 'inception'::text, 'letter'::text]))),
    CONSTRAINT core_bgl_task_state_check CHECK ((state = ANY (ARRAY['pending'::text, 'done'::text, 'cancelled'::text])))
);

-- next
CREATE SEQUENCE core_bgl_task_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_bgl_task_id_seq OWNED BY core_bgl_task.id;

-- next
CREATE TABLE core_book (
    id bigint NOT NULL,
    source text NOT NULL,
    source_key text NOT NULL,
    plugin text,
    base_id text,
    kind text NOT NULL,
    title text NOT NULL,
    content text NOT NULL,
    metadata jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE SEQUENCE core_book_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_book_id_seq OWNED BY core_book.id;

-- next
CREATE TABLE core_character_creation (
    character_id integer NOT NULL,
    recipe jsonb NOT NULL,
    revision integer DEFAULT 1 NOT NULL,
    creation_key uuid,
    requested_session uuid,
    playthrough_id uuid,
    base_formid character varying(8),
    spawn_name character varying(255),
    bound_rid character varying(8),
    bound_session uuid
);

-- next
CREATE TABLE core_chat_mode (
    id integer NOT NULL,
    mode_key text NOT NULL,
    name text NOT NULL,
    connector_id integer,
    "position" integer DEFAULT 0 NOT NULL,
    icon text DEFAULT 'chat'::text NOT NULL,
    color text DEFAULT ''::text NOT NULL,
    in_rotation boolean DEFAULT true NOT NULL,
    is_standard boolean DEFAULT false NOT NULL,
    CONSTRAINT core_chat_mode_color CHECK (((color = ''::text) OR (color ~ '^#[0-9a-fA-F]{6}$'::text))),
    CONSTRAINT core_chat_mode_icon CHECK ((icon ~ '^[a-z][a-z0-9-]{0,31}$'::text)),
    CONSTRAINT core_chat_mode_key CHECK (((mode_key ~ '^[a-z][a-z0-9_]{0,31}$'::text) AND (mode_key <> 'rotate'::text))),
    CONSTRAINT core_chat_mode_name CHECK (((length(btrim(name)) >= 1) AND (length(btrim(name)) <= 40))),
    CONSTRAINT core_chat_mode_standard CHECK ((is_standard = (mode_key = 'standard'::text)))
);

-- next
CREATE SEQUENCE core_chat_mode_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_chat_mode_id_seq OWNED BY core_chat_mode.id;

-- next
CREATE TABLE core_combat_bark (
    playthrough_id uuid NOT NULL,
    admitted_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_come_closer_issued (
    issue_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    gamets bigint NOT NULL,
    action text DEFAULT 'come_closer'::text NOT NULL,
    CONSTRAINT core_come_closer_issued_action CHECK ((action = ANY (ARRAY['come_closer'::text, 'toast'::text, 'follow_player'::text, 'wait_here'::text, 'use_soulgaze'::text, 'follow_actor'::text, 'open_inventory'::text]))),
    CONSTRAINT core_come_closer_issued_character CHECK ((character_id >= 1)),
    CONSTRAINT core_come_closer_issued_gamets CHECK ((gamets >= 0))
);

-- next
CREATE SEQUENCE core_come_closer_issued_issue_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_come_closer_issued_issue_id_seq OWNED BY core_come_closer_issued.issue_id;

-- next
CREATE TABLE core_companion_reading (
    playthrough_id uuid NOT NULL,
    state jsonb NOT NULL
);

-- next
CREATE TABLE core_config_setting (
    config_key text NOT NULL,
    config_value jsonb NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_config_setting_key_check CHECK (((char_length(config_key) >= 1) AND (char_length(config_key) <= 128)))
);

-- next
CREATE TABLE core_context_event (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    event_type text NOT NULL,
    gamets bigint NOT NULL,
    gametm bigint NOT NULL,
    recorded_at timestamp(6) with time zone NOT NULL,
    dialogue_status text,
    characters_present jsonb DEFAULT '[]'::jsonb NOT NULL,
    location_id bigint,
    party jsonb DEFAULT '[]'::jsonb NOT NULL,
    payload jsonb DEFAULT '{}'::jsonb NOT NULL,
    context_metadata jsonb DEFAULT '{}'::jsonb NOT NULL,
    request_id text,
    chain_id text,
    updated_at timestamp(6) with time zone NOT NULL,
    expires_gamets bigint,
    CONSTRAINT core_context_event_gametm_check CHECK ((gametm >= 0)),
    CONSTRAINT core_context_event_gamets_check CHECK ((gamets >= 0))
);

-- next
CREATE SEQUENCE core_context_event_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_context_event_id_seq OWNED BY core_context_event.id;

-- next
CREATE UNLOGGED TABLE core_creator_item_scan (
    singleton boolean DEFAULT true NOT NULL,
    session_id uuid NOT NULL,
    scan_id uuid NOT NULL,
    items jsonb NOT NULL,
    CONSTRAINT core_creator_item_scan_singleton_check CHECK (singleton)
);

-- next
CREATE TABLE core_dialogue_request (
    id bigint NOT NULL,
    request_id text NOT NULL,
    request_created_at timestamp(6) with time zone NOT NULL,
    request_type text NOT NULL,
    chain_id text NOT NULL,
    speaker_rid text NOT NULL,
    listener_rid text,
    input_mode text,
    request_payload jsonb NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    completed_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    cancelled_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    status text DEFAULT 'pending'::text NOT NULL,
    gamets bigint NOT NULL,
    gametm bigint NOT NULL,
    speaker_character_id integer,
    listener_character_id integer,
    rechat_open boolean DEFAULT false NOT NULL,
    conversation_id uuid,
    CONSTRAINT core_dialogue_request_payload_check CHECK ((jsonb_typeof(request_payload) = 'object'::text)),
    CONSTRAINT core_dialogue_request_status_check CHECK ((status = ANY (ARRAY['pending'::text, 'completed'::text, 'cancelled'::text])))
);

-- next
CREATE SEQUENCE core_dialogue_request_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_dialogue_request_id_seq OWNED BY core_dialogue_request.id;

-- next
CREATE TABLE core_director_moment (
    id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    source character varying(16) NOT NULL,
    judged boolean DEFAULT false NOT NULL,
    status character varying(16) NOT NULL,
    roster jsonb DEFAULT '[]'::jsonb NOT NULL,
    direction text,
    reason character varying(200),
    created_at timestamp(6) with time zone NOT NULL,
    expires_at timestamp(6) with time zone NOT NULL,
    claimed_at timestamp(6) with time zone,
    CONSTRAINT core_director_moment_direction CHECK (((direction IS NULL) OR ((char_length(direction) >= 1) AND (char_length(direction) <= 1000)))),
    CONSTRAINT core_director_moment_offer CHECK ((((status)::text = 'declined'::text) OR (direction IS NOT NULL))),
    CONSTRAINT core_director_moment_roster CHECK ((jsonb_typeof(roster) = 'array'::text)),
    CONSTRAINT core_director_moment_source CHECK (((source)::text = ANY ((ARRAY['rule'::character varying, 'judgement'::character varying, 'plugin'::character varying])::text[]))),
    CONSTRAINT core_director_moment_status CHECK (((status)::text = ANY ((ARRAY['offered'::character varying, 'claimed'::character varying, 'declined'::character varying])::text[]))),
    CONSTRAINT core_director_moment_time CHECK ((expires_at >= created_at))
);

-- next
CREATE TABLE core_director_scene_note (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    note_id uuid NOT NULL,
    text text NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    expires_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_director_scene_note_text CHECK (((octet_length(text) >= 1) AND (octet_length(text) <= 500))),
    CONSTRAINT core_director_scene_note_time CHECK ((expires_at > created_at))
);

-- next
CREATE SEQUENCE core_director_scene_note_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_director_scene_note_id_seq OWNED BY core_director_scene_note.id;

-- next
CREATE TABLE core_director_scene_plan (
    id bigint NOT NULL,
    plan_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    request_id uuid NOT NULL,
    schema_version smallint NOT NULL,
    status text NOT NULL,
    document jsonb NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_director_scene_plan_document CHECK (((octet_length((document)::text) >= 2) AND (octet_length((document)::text) <= 32768))),
    CONSTRAINT core_director_scene_plan_status CHECK ((status = ANY (ARRAY['pending'::text, 'published'::text, 'cancelled'::text, 'superseded'::text]))),
    CONSTRAINT core_director_scene_plan_version CHECK ((schema_version = 1))
);

-- next
CREATE SEQUENCE core_director_scene_plan_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_director_scene_plan_id_seq OWNED BY core_director_scene_plan.id;

-- next
CREATE TABLE core_edit_audit (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    channel text NOT NULL,
    remote_addr text,
    action text NOT NULL,
    entity text NOT NULL,
    entity_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
    before jsonb,
    after jsonb,
    branch_id uuid,
    CONSTRAINT core_edit_audit_channel_check CHECK ((channel = ANY (ARRAY['web'::text, 'game'::text, 'mcp'::text, 'plugin'::text]))),
    CONSTRAINT core_edit_audit_entity_check CHECK ((entity = ANY ('{event,memory,digest,save}'::text[])))
);

-- next
ALTER TABLE core_edit_audit ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME core_edit_audit_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_faction (
    id integer NOT NULL,
    plugin character varying(255) NOT NULL,
    local_formid character varying(8) NOT NULL,
    game_name character varying(128) DEFAULT ''::character varying NOT NULL,
    is_vendor boolean DEFAULT false NOT NULL,
    custom_name character varying(128) DEFAULT NULL::character varying,
    custom_description character varying(480) DEFAULT NULL::character varying,
    visibility character varying(8) DEFAULT NULL::character varying,
    editor_id character varying(255) DEFAULT NULL::character varying,
    CONSTRAINT core_faction_visibility_check CHECK (((visibility)::text = ANY ((ARRAY['public'::character varying, 'secret'::character varying, 'hidden'::character varying])::text[])))
);

-- next
CREATE TABLE core_faction_catalog_state (
    id smallint NOT NULL,
    export_id text,
    load_order_fingerprint character varying(64) DEFAULT NULL::character varying,
    game_factions integer DEFAULT 0 NOT NULL,
    last_full_export_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_faction_catalog_state_single CHECK ((id = 1))
);

-- next
ALTER TABLE core_faction ALTER COLUMN id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_faction_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_game_files (
    canonical_name text NOT NULL,
    reported_name text NOT NULL,
    is_light boolean DEFAULT false NOT NULL,
    compile_index integer DEFAULT 0 NOT NULL,
    small_file_compile_index integer DEFAULT 0 NOT NULL,
    partial_index integer DEFAULT 0 NOT NULL,
    formid_prefix text DEFAULT ''::text NOT NULL,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_game_milestone (
    milestone_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    kind text NOT NULL,
    subject_plugin text NOT NULL,
    subject_form_id text NOT NULL,
    subject_editor_id text,
    stage integer,
    log_entry smallint,
    aliases jsonb DEFAULT '{}'::jsonb NOT NULL,
    gamets bigint NOT NULL,
    gametm bigint NOT NULL,
    detected_by text NOT NULL,
    session_id uuid NOT NULL,
    recorded_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_game_milestone_aliases CHECK ((jsonb_typeof(aliases) = 'object'::text)),
    CONSTRAINT core_game_milestone_detected CHECK ((detected_by = ANY (ARRAY['live'::text, 'snapshot'::text]))),
    CONSTRAINT core_game_milestone_form CHECK ((subject_form_id ~ '^[0-9A-F]{6}$'::text)),
    CONSTRAINT core_game_milestone_kind CHECK ((kind = ANY (ARRAY['quest_stage'::text, 'actor_death'::text, 'hold_owner'::text, 'hold_jarl'::text, 'house_owned'::text, 'hold_bounty'::text]))),
    CONSTRAINT core_game_milestone_stage CHECK ((((kind = ANY (ARRAY['quest_stage'::text, 'hold_owner'::text])) = (stage IS NOT NULL)) AND ((kind <> 'hold_owner'::text) OR (stage = ANY (ARRAY[1, 2]))))),
    CONSTRAINT core_game_milestone_time CHECK (((gamets >= 0) AND (gametm >= 0)))
);

-- next
CREATE SEQUENCE core_game_milestone_milestone_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_game_milestone_milestone_id_seq OWNED BY core_game_milestone.milestone_id;

-- next
CREATE TABLE core_gesture_clip (
    id character varying(58) NOT NULL,
    name character varying(80) NOT NULL,
    category character varying(48) NOT NULL,
    mod character varying(100) NOT NULL,
    animation character varying(220) NOT NULL,
    gender character varying(6) NOT NULL,
    enabled boolean NOT NULL,
    CONSTRAINT core_gesture_clip_category_check CHECK (((category)::text ~ '^[a-z][a-z0-9_]*$'::text)),
    CONSTRAINT core_gesture_clip_gender_check CHECK (((gender)::text = ANY ((ARRAY['any'::character varying, 'female'::character varying, 'male'::character varying])::text[]))),
    CONSTRAINT core_gesture_clip_id_check CHECK (((id)::text ~ '^[A-Za-z][A-Za-z0-9_]*$'::text))
);

-- next
CREATE TABLE core_gesture_variant (
    id bigint NOT NULL,
    cue_key text NOT NULL,
    donor_identity text NOT NULL,
    donor_row smallint NOT NULL,
    donor_event text NOT NULL,
    record_match text NOT NULL,
    record_editor_id text,
    plugin text,
    local_form_id text,
    record_conditions smallint,
    qualification_status text DEFAULT 'pending'::text NOT NULL,
    qualification_note text DEFAULT ''::text NOT NULL,
    enabled boolean DEFAULT false NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    is_custom boolean DEFAULT false NOT NULL,
    CONSTRAINT core_gesture_variant_conditions_check CHECK (((record_conditions IS NULL) OR (record_conditions >= 0))),
    CONSTRAINT core_gesture_variant_cue_check CHECK ((cue_key ~ '^[a-z][a-z0-9_]{0,47}$'::text)),
    CONSTRAINT core_gesture_variant_enabled_check CHECK (((NOT enabled) OR ((qualification_status <> 'rejected'::text) AND (record_match <> 'absent'::text) AND (cue_key ~ '^[a-z][a-z0-9_]{0,47}$'::text) AND (donor_identity ~ '^([A-Za-z][A-Za-z0-9_]{0,63}|custom:[A-Za-z0-9][A-Za-z0-9_.:-]{0,63})$'::text) AND (donor_event ~ '^[A-Za-z_][A-Za-z0-9_]{0,63}$'::text) AND (record_editor_id IS NOT NULL) AND (record_editor_id ~ '^[A-Za-z_][A-Za-z0-9_]{0,63}$'::text) AND (plugin IS NOT NULL) AND (plugin ~* '^[A-Za-z0-9][A-Za-z0-9 ._-]{0,118}\.(esm|esp|esl)$'::text) AND (local_form_id IS NOT NULL) AND (local_form_id ~ '^00[0-9A-F]{6}$'::text) AND (local_form_id <> '00000000'::text)))),
    CONSTRAINT core_gesture_variant_form_check CHECK (((local_form_id IS NULL) OR (local_form_id ~ '^[0-9A-F]{8}$'::text))),
    CONSTRAINT core_gesture_variant_match_check CHECK ((record_match = ANY (ARRAY['editor_id'::text, 'event_only'::text, 'equivalent'::text, 'absent'::text]))),
    CONSTRAINT core_gesture_variant_owner_check CHECK ((((NOT is_custom) AND (donor_identity !~~ 'custom:%'::text) AND ((donor_row < 1001) OR (donor_row > 1128))) OR (is_custom AND (donor_identity ~ '^custom:[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$'::text) AND ((donor_row >= 1001) AND (donor_row <= 1128)) AND (record_match = 'equivalent'::text) AND (record_conditions IS NULL) AND (plugin ~ '^[A-Za-z0-9][A-Za-z0-9 ._-]{0,118}\.(esm|esp|esl)$'::text) AND (local_form_id ~ '^00[0-9A-F]{6}$'::text) AND (local_form_id <> '00000000'::text) AND (record_editor_id ~ '^[A-Za-z_][A-Za-z0-9_]{0,63}$'::text) AND (donor_event ~ '^[A-Za-z_][A-Za-z0-9_]{0,63}$'::text) AND (char_length(qualification_note) <= 500)))),
    CONSTRAINT core_gesture_variant_record_check CHECK ((((record_match = 'absent'::text) = (local_form_id IS NULL)) AND ((plugin IS NULL) = (local_form_id IS NULL)) AND ((record_editor_id IS NULL) = (local_form_id IS NULL)))),
    CONSTRAINT core_gesture_variant_row_check CHECK ((donor_row > 0)),
    CONSTRAINT core_gesture_variant_status_check CHECK ((qualification_status = ANY (ARRAY['pending'::text, 'qualified'::text, 'rejected'::text])))
);

-- next
CREATE TABLE core_gesture_variant_choice (
    donor_identity text NOT NULL,
    enabled boolean NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE SEQUENCE core_gesture_variant_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_gesture_variant_id_seq OWNED BY core_gesture_variant.id;

-- next
CREATE TABLE core_interact_composition (
    composition_id text NOT NULL,
    revision bigint NOT NULL,
    based_on_code_rev integer NOT NULL,
    overrides jsonb,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_interact_composition_base CHECK (((based_on_code_rev >= 1) AND (based_on_code_rev <= 32767))),
    CONSTRAINT core_interact_composition_id CHECK ((composition_id ~ '^[a-z][a-z0-9_]{0,16}:[a-z][a-z0-9_]{0,32}$'::text)),
    CONSTRAINT core_interact_composition_overrides CHECK (((overrides IS NULL) OR ((jsonb_typeof(overrides) = 'object'::text) AND (octet_length((overrides)::text) <= 12000)))),
    CONSTRAINT core_interact_composition_revision CHECK (((revision >= 1) AND (revision <= 65535)))
);

-- next
CREATE TABLE core_interact_receipt (
    run_id uuid NOT NULL,
    steps jsonb NOT NULL,
    narration text NOT NULL,
    recorded_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_interact_run (
    run_id uuid NOT NULL,
    request_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    composition_id text NOT NULL,
    composition_rev integer NOT NULL,
    target_rid character(8) NOT NULL,
    plan jsonb NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    expires_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_interact_run_composition CHECK ((composition_id ~ '^[a-z][a-z0-9_]{0,16}:[a-z][a-z0-9_]{0,32}$'::text)),
    CONSTRAINT core_interact_run_rev CHECK (((composition_rev >= 1) AND (composition_rev <= 2147483647))),
    CONSTRAINT core_interact_run_target_rid CHECK (((target_rid ~ '^[0-9A-F]{8}$'::text) AND (target_rid <> '00000000'::bpchar)))
);

-- next
CREATE TABLE core_item_description (
    plugin character varying(255) NOT NULL,
    baseid character varying(8) NOT NULL,
    reported_plugin text NOT NULL,
    name text NOT NULL,
    description text NOT NULL,
    catalog_version text NOT NULL,
    row_sha256 character varying(64) NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    tags text DEFAULT ''::text NOT NULL,
    CONSTRAINT core_item_description_baseid_check CHECK (((baseid)::text ~ '^00[0-9A-F]{6}$'::text)),
    CONSTRAINT core_item_description_check CHECK ((((plugin)::text !~~ '%.esl'::text) OR ((baseid)::text ~ '^00000[0-9A-F]{3}$'::text))),
    CONSTRAINT core_item_description_plugin_check CHECK ((((plugin)::text <> ''::text) AND ((plugin)::text = lower(btrim((plugin)::text)))))
);

-- next
CREATE TABLE core_item_description_custom (
    plugin character varying(255) NOT NULL,
    baseid character varying(8) NOT NULL,
    name text,
    description text,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    origin text DEFAULT 'manual'::text NOT NULL,
    tags text DEFAULT ''::text NOT NULL,
    CONSTRAINT core_item_description_custom_baseid_check CHECK (((baseid)::text ~ '^00[0-9A-F]{6}$'::text)),
    CONSTRAINT core_item_description_custom_check CHECK ((((plugin)::text !~~ '%.esl'::text) OR ((baseid)::text ~ '^00000[0-9A-F]{3}$'::text))),
    CONSTRAINT core_item_description_custom_origin_check CHECK ((origin = ANY (ARRAY['manual'::text, 'import'::text, 'game'::text, 'picture'::text]))),
    CONSTRAINT core_item_description_custom_plugin_check CHECK ((((plugin)::text <> ''::text) AND ((plugin)::text = lower(btrim((plugin)::text)))))
);

-- next
CREATE TABLE core_itt_connector (
    id integer NOT NULL,
    driver text,
    label text,
    metadata jsonb,
    api_badge_id integer,
    url text
);

-- next
CREATE SEQUENCE core_itt_connector_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_itt_connector_id_seq OWNED BY core_itt_connector.id;

-- next
CREATE TABLE core_llm_connector (
    id integer NOT NULL,
    label text,
    metadata jsonb,
    url text,
    model text,
    provider text,
    driver text,
    reasoning_model integer,
    max_tokens integer,
    enforce_json integer DEFAULT 1 NOT NULL,
    prefill_json integer DEFAULT 0 NOT NULL,
    api_badge_id integer,
    json_schema integer,
    temperature numeric,
    presence_penalty numeric,
    frequency_penalty numeric,
    repetition_penalty numeric,
    top_p numeric,
    top_k integer,
    min_p numeric,
    top_a numeric,
    service text,
    turbo integer DEFAULT 0 NOT NULL
);

-- next
CREATE SEQUENCE core_llm_connector_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_llm_connector_id_seq OWNED BY core_llm_connector.id;

-- next
CREATE TABLE core_llm_request_log (
    id bigint NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    finished_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    duration_ms integer,
    status text DEFAULT 'running'::text NOT NULL,
    purpose text,
    correlation_id text,
    replay_of_id bigint,
    connector_id integer,
    driver text NOT NULL,
    model text NOT NULL,
    connector_settings jsonb NOT NULL,
    request jsonb NOT NULL,
    request_body jsonb,
    http_status integer,
    response_content text,
    response_data jsonb,
    response_envelope jsonb,
    finish_reason text,
    usage jsonb,
    prompt_tokens integer,
    completion_tokens integer,
    total_tokens integer,
    cost double precision,
    error_class text,
    error_message text,
    first_token_ms integer
);

-- next
CREATE SEQUENCE core_llm_request_log_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_llm_request_log_id_seq OWNED BY core_llm_request_log.id;

-- next
CREATE TABLE core_location (
    location_id bigint NOT NULL,
    kind character varying(16) NOT NULL,
    plugin character varying(255) DEFAULT NULL::character varying,
    baseid character varying(8) DEFAULT NULL::character varying,
    name text NOT NULL,
    editor_id text,
    parent_location_id bigint,
    parent_plugin character varying(255) DEFAULT NULL::character varying,
    parent_baseid character varying(8) DEFAULT NULL::character varying,
    hold_location_id bigint,
    keywords jsonb DEFAULT '[]'::jsonb NOT NULL,
    tags jsonb DEFAULT '[]'::jsonb NOT NULL,
    map_worldspace_id bigint,
    map_x double precision,
    map_y double precision,
    position_source character varying(32) DEFAULT 'none'::character varying NOT NULL,
    radius double precision,
    source character varying(32) NOT NULL,
    playthrough_id uuid,
    last_seen_rid character varying(8) DEFAULT NULL::character varying,
    created_at timestamp(6) with time zone NOT NULL,
    updated_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_location_baseid_check CHECK (((baseid IS NULL) OR ((baseid)::text ~ '^00[0-9A-F]{6}$'::text))),
    CONSTRAINT core_location_check CHECK ((((kind)::text = 'game'::text) = ((plugin IS NOT NULL) AND (baseid IS NOT NULL)))),
    CONSTRAINT core_location_check1 CHECK ((((kind)::text <> 'player'::text) OR (playthrough_id IS NOT NULL))),
    CONSTRAINT core_location_kind_check CHECK (((kind)::text = ANY ((ARRAY['game'::character varying, 'curated'::character varying, 'player'::character varying])::text[]))),
    CONSTRAINT core_location_parent_baseid_check CHECK (((parent_baseid IS NULL) OR ((parent_baseid)::text ~ '^00[0-9A-F]{6}$'::text))),
    CONSTRAINT core_location_parent_plugin_check CHECK (((parent_plugin IS NULL) OR (((parent_plugin)::text <> ''::text) AND ((parent_plugin)::text = lower(btrim((parent_plugin)::text)))))),
    CONSTRAINT core_location_plugin_check CHECK (((plugin IS NULL) OR (((plugin)::text <> ''::text) AND ((plugin)::text = lower(btrim((plugin)::text))))))
);

-- next
CREATE TABLE core_location_catalog_state (
    id smallint NOT NULL,
    export_id text,
    load_order_fingerprint character varying(64) DEFAULT NULL::character varying,
    game_locations integer DEFAULT 0 NOT NULL,
    last_full_export_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_location_catalog_state_single CHECK ((id = 1))
);

-- next
CREATE TABLE core_location_custom (
    location_id bigint NOT NULL,
    name text,
    description text,
    tags jsonb,
    hidden boolean DEFAULT false NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE SEQUENCE core_location_location_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_location_location_id_seq OWNED BY core_location.location_id;

-- next
CREATE TABLE core_location_marker (
    id bigint NOT NULL,
    location_id bigint NOT NULL,
    marker_type character varying(32) NOT NULL,
    plugin character varying(255) NOT NULL,
    baseid character varying(8) NOT NULL,
    cell_plugin character varying(255) DEFAULT NULL::character varying,
    cell_baseid character varying(8) DEFAULT NULL::character varying,
    interior boolean,
    worldspace_id bigint,
    x double precision,
    y double precision,
    z double precision,
    disabled boolean DEFAULT false NOT NULL,
    map_icon smallint,
    CONSTRAINT core_location_marker_baseid_check CHECK (((baseid IS NULL) OR ((baseid)::text ~ '^00[0-9A-F]{6}$'::text))),
    CONSTRAINT core_location_marker_cell_baseid_check CHECK (((cell_baseid IS NULL) OR ((cell_baseid)::text ~ '^00[0-9A-F]{6}$'::text))),
    CONSTRAINT core_location_marker_cell_plugin_check CHECK (((cell_plugin IS NULL) OR (((cell_plugin)::text <> ''::text) AND ((cell_plugin)::text = lower(btrim((cell_plugin)::text)))))),
    CONSTRAINT core_location_marker_marker_type_check CHECK (((marker_type)::text = ANY ((ARRAY['location_center'::character varying, 'inside_entrance'::character varying, 'boss_treasure'::character varying, 'outside_entrance'::character varying, 'map_marker'::character varying, 'world_marker'::character varying, 'horse_marker'::character varying, 'outside_door'::character varying])::text[]))),
    CONSTRAINT core_location_marker_plugin_check CHECK (((plugin IS NULL) OR (((plugin)::text <> ''::text) AND ((plugin)::text = lower(btrim((plugin)::text))))))
);

-- next
CREATE SEQUENCE core_location_marker_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_location_marker_id_seq OWNED BY core_location_marker.id;

-- next
CREATE TABLE core_location_state (
    playthrough_id uuid NOT NULL,
    location_id bigint NOT NULL,
    cleared boolean NOT NULL,
    updated_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_location_visited (
    playthrough_id uuid NOT NULL,
    location_id bigint NOT NULL
);

-- next
CREATE TABLE core_media_request_log (
    id bigint NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    duration_ms integer NOT NULL,
    kind text NOT NULL,
    status text NOT NULL,
    correlation_id text,
    connector_id integer,
    driver text NOT NULL,
    model text NOT NULL,
    input_text text,
    output_text text,
    details jsonb NOT NULL,
    error_message text
);

-- next
CREATE SEQUENCE core_media_request_log_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_media_request_log_id_seq OWNED BY core_media_request_log.id;

-- next
CREATE TABLE core_memory (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    gametm bigint NOT NULL,
    from_gamets bigint NOT NULL,
    source_type text NOT NULL,
    source_key text NOT NULL,
    source_id_from bigint,
    source_id_to bigint,
    episode integer DEFAULT 1 NOT NULL,
    owner_character_id integer,
    character_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
    location_id bigint,
    text text NOT NULL,
    tags text DEFAULT ''::text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    search_fts tsvector GENERATED ALWAYS AS ((setweight(to_tsvector('simple'::regconfig, COALESCE(text, ''::text)), 'A'::"char") || setweight(to_tsvector('simple'::regconfig, COALESCE(tags, ''::text)), 'B'::"char"))) STORED,
    embedding_384 vector(384) DEFAULT NULL::vector,
    embedding_model text,
    embedded_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    emotion text DEFAULT ''::text NOT NULL,
    importance double precision DEFAULT 0.5 NOT NULL,
    memory_type text DEFAULT 'experience'::text NOT NULL,
    status text DEFAULT 'active'::text NOT NULL,
    revision integer DEFAULT 0 NOT NULL,
    plugin_id text,
    reinforces_id bigint,
    CONSTRAINT core_memory_status CHECK ((status = ANY (ARRAY['active'::text, 'forgotten'::text, 'skipped'::text])))
);

-- next
CREATE SEQUENCE core_memory_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_memory_id_seq OWNED BY core_memory.id;

-- next
CREATE TABLE core_memory_recall_audit (
    id bigint NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    request_id text NOT NULL,
    chain_id text,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    gamets bigint NOT NULL,
    phase text NOT NULL,
    input_mode text,
    query_text text NOT NULL,
    minime jsonb NOT NULL,
    search jsonb NOT NULL,
    outcome text NOT NULL,
    reason text NOT NULL,
    memory_ids jsonb DEFAULT '[]'::jsonb NOT NULL,
    candidate_count integer DEFAULT 0 NOT NULL,
    candidates jsonb DEFAULT '[]'::jsonb NOT NULL,
    search_ms integer,
    error_message text,
    CONSTRAINT core_memory_recall_audit_counts_check CHECK (((candidate_count >= 0) AND ((search_ms IS NULL) OR (search_ms >= 0)))),
    CONSTRAINT core_memory_recall_audit_json_check CHECK (((jsonb_typeof(minime) = 'object'::text) AND (jsonb_typeof(search) = 'object'::text) AND (jsonb_typeof(memory_ids) = 'array'::text) AND (jsonb_typeof(candidates) = 'array'::text))),
    CONSTRAINT core_memory_recall_audit_outcome_check CHECK ((outcome = ANY (ARRAY['found'::text, 'none'::text, 'skipped'::text, 'disabled'::text, 'failed'::text]))),
    CONSTRAINT core_memory_recall_audit_phase_check CHECK ((phase = ANY (ARRAY['prompt'::text, 'after_reply'::text])))
);

-- next
COMMENT ON TABLE core_memory_recall_audit IS 'One memory search of a dialogue request: the MiniMe answer, how it searched, what it found and why not.';

-- next
CREATE SEQUENCE core_memory_recall_audit_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_memory_recall_audit_id_seq OWNED BY core_memory_recall_audit.id;

-- next
CREATE TABLE core_message_queue (
    id bigint NOT NULL,
    message_type text NOT NULL,
    payload jsonb,
    request_id text NOT NULL,
    request_scope text NOT NULL,
    request_created_at timestamp(6) with time zone NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    status text DEFAULT 'pending'::text NOT NULL,
    completed_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    delivered_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    cancelled_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    expires_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    notified_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    notify_attempts integer DEFAULT 0 NOT NULL,
    last_error text,
    notify_clients boolean DEFAULT true NOT NULL,
    request_payload jsonb,
    CONSTRAINT core_message_queue_cancelled_at_check CHECK (((status = 'cancelled'::text) = (cancelled_at IS NOT NULL))),
    CONSTRAINT core_message_queue_completed_at_check CHECK ((((status = ANY (ARRAY['completed'::text, 'delivered'::text])) AND (completed_at IS NOT NULL)) OR ((status = 'pending'::text) AND (completed_at IS NULL)) OR (status = ANY (ARRAY['cancelled'::text, 'expired'::text])))),
    CONSTRAINT core_message_queue_delivered_at_check CHECK (((status = 'delivered'::text) = (delivered_at IS NOT NULL))),
    CONSTRAINT core_message_queue_message_type_check CHECK (((char_length(message_type) >= 1) AND (char_length(message_type) <= 64))),
    CONSTRAINT core_message_queue_notify_attempts_check CHECK ((notify_attempts >= 0)),
    CONSTRAINT core_message_queue_payload_check CHECK ((((status = 'pending'::text) AND (payload IS NULL)) OR ((status = ANY (ARRAY['completed'::text, 'delivered'::text])) AND (jsonb_typeof(payload) = 'object'::text)) OR (status = ANY (ARRAY['cancelled'::text, 'expired'::text])))),
    CONSTRAINT core_message_queue_request_id_check CHECK (((char_length(request_id) >= 1) AND (char_length(request_id) <= 64))),
    CONSTRAINT core_message_queue_request_scope_check CHECK (((char_length(request_scope) >= 1) AND (char_length(request_scope) <= 128))),
    CONSTRAINT core_message_queue_status_check CHECK ((status = ANY (ARRAY['pending'::text, 'completed'::text, 'delivered'::text, 'cancelled'::text, 'expired'::text])))
);

-- next
CREATE SEQUENCE core_message_queue_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_message_queue_id_seq OWNED BY core_message_queue.id;

-- next
CREATE TABLE core_music_connector (
    id integer NOT NULL,
    label text NOT NULL,
    driver text NOT NULL,
    model text NOT NULL,
    url text,
    duration integer,
    style text NOT NULL,
    conversion text DEFAULT 'off'::text NOT NULL
);

-- next
CREATE SEQUENCE core_music_connector_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_music_connector_id_seq OWNED BY core_music_connector.id;

-- next
CREATE TABLE core_narrator_authored (
    playthrough_id uuid NOT NULL,
    narrator_id uuid NOT NULL,
    revision integer NOT NULL,
    imported_revision integer,
    settings jsonb NOT NULL,
    field_revisions jsonb DEFAULT '{}'::jsonb NOT NULL,
    create_request_id uuid,
    create_digest text,
    retired boolean DEFAULT false NOT NULL,
    branch_revision integer,
    plugin_id text,
    plugin_hidden boolean DEFAULT false NOT NULL,
    CONSTRAINT core_narrator_authored_create_request_pair CHECK ((((create_request_id IS NULL) AND (create_digest IS NULL)) OR ((create_request_id IS NOT NULL) AND (create_digest IS NOT NULL) AND (create_digest ~ '^[0-9a-f]{64}$'::text)))),
    CONSTRAINT core_narrator_authored_field_revisions_check CHECK ((jsonb_typeof(field_revisions) = 'object'::text)),
    CONSTRAINT core_narrator_authored_import CHECK (((imported_revision IS NULL) OR ((imported_revision >= 1) AND (imported_revision <= revision)))),
    CONSTRAINT core_narrator_authored_revision CHECK (((revision >= 1) AND (revision <= 2147483647))),
    CONSTRAINT core_narrator_authored_settings_shape CHECK (((jsonb_typeof(settings) = 'object'::text) AND ((settings - ARRAY['name'::text, 'personality'::text, 'background'::text, 'style'::text, 'voice'::text, 'profile_id'::text, 'read_all_history'::text, 'welcome_enabled'::text, 'random_enabled'::text, 'bored_enabled'::text, 'quest_comment_enabled'::text, 'books_only_narrator'::text, 'narrator_actions_enabled'::text, 'welcome_cooldown'::text, 'book_lines_per_batch'::text, 'random_chance'::text, 'random_cooldown'::text, 'bored_chance'::text, 'quest_comment_chance'::text, 'quest_comment_cooldown'::text, 'book_mode'::text, 'prompt_head'::text, 'goals'::text, 'oghma_knowledge_tags'::text, 'welcome_prompt'::text, 'random_prompt'::text, 'bored_prompt'::text, 'quest_comment_prompt'::text]) = '{}'::jsonb) AND jsonb_exists_all(settings, ARRAY['name'::text, 'personality'::text, 'background'::text, 'style'::text, 'voice'::text, 'profile_id'::text, 'read_all_history'::text]) AND (jsonb_typeof((settings -> 'name'::text)) = 'string'::text) AND ((octet_length((settings ->> 'name'::text)) >= 1) AND (octet_length((settings ->> 'name'::text)) <= 120)) AND (jsonb_typeof((settings -> 'personality'::text)) = 'string'::text) AND (octet_length((settings ->> 'personality'::text)) <= 4000) AND (jsonb_typeof((settings -> 'background'::text)) = 'string'::text) AND (octet_length((settings ->> 'background'::text)) <= 8000) AND (jsonb_typeof((settings -> 'style'::text)) = 'string'::text) AND (octet_length((settings ->> 'style'::text)) <= 4000) AND (jsonb_typeof((settings -> 'voice'::text)) = 'string'::text) AND (octet_length((settings ->> 'voice'::text)) <= 256) AND (jsonb_typeof((settings -> 'read_all_history'::text)) = 'boolean'::text) AND ((jsonb_typeof((settings -> 'profile_id'::text)) = 'null'::text) OR ((jsonb_typeof((settings -> 'profile_id'::text)) = 'number'::text) AND ((settings ->> 'profile_id'::text) ~ '^[1-9][0-9]{0,9}$'::text) AND (((settings ->> 'profile_id'::text))::numeric <= (2147483647)::numeric))) AND ((NOT jsonb_exists(settings, 'welcome_enabled'::text)) OR (jsonb_typeof((settings -> 'welcome_enabled'::text)) = 'boolean'::text)) AND ((NOT jsonb_exists(settings, 'random_enabled'::text)) OR (jsonb_typeof((settings -> 'random_enabled'::text)) = 'boolean'::text)) AND ((NOT jsonb_exists(settings, 'bored_enabled'::text)) OR (jsonb_typeof((settings -> 'bored_enabled'::text)) = 'boolean'::text)) AND ((NOT jsonb_exists(settings, 'quest_comment_enabled'::text)) OR (jsonb_typeof((settings -> 'quest_comment_enabled'::text)) = 'boolean'::text)) AND ((NOT jsonb_exists(settings, 'books_only_narrator'::text)) OR (jsonb_typeof((settings -> 'books_only_narrator'::text)) = 'boolean'::text)) AND ((NOT jsonb_exists(settings, 'narrator_actions_enabled'::text)) OR (jsonb_typeof((settings -> 'narrator_actions_enabled'::text)) = 'boolean'::text)) AND ((NOT jsonb_exists(settings, 'welcome_cooldown'::text)) OR ((jsonb_typeof((settings -> 'welcome_cooldown'::text)) = 'number'::text) AND ((settings ->> 'welcome_cooldown'::text) ~ '^[0-9]{1,16}$'::text) AND ((((settings ->> 'welcome_cooldown'::text))::numeric >= (1)::numeric) AND (((settings ->> 'welcome_cooldown'::text))::numeric <= (1440)::numeric)))) AND ((NOT jsonb_exists(settings, 'book_lines_per_batch'::text)) OR ((jsonb_typeof((settings -> 'book_lines_per_batch'::text)) = 'number'::text) AND ((settings ->> 'book_lines_per_batch'::text) ~ '^[0-9]{1,16}$'::text) AND ((((settings ->> 'book_lines_per_batch'::text))::numeric >= (1)::numeric) AND (((settings ->> 'book_lines_per_batch'::text))::numeric <= ('9007199254740991'::bigint)::numeric)))) AND ((NOT jsonb_exists(settings, 'random_chance'::text)) OR ((jsonb_typeof((settings -> 'random_chance'::text)) = 'number'::text) AND ((settings ->> 'random_chance'::text) ~ '^[0-9]{1,16}$'::text) AND ((((settings ->> 'random_chance'::text))::numeric >= (1)::numeric) AND (((settings ->> 'random_chance'::text))::numeric <= (100)::numeric)))) AND ((NOT jsonb_exists(settings, 'random_cooldown'::text)) OR ((jsonb_typeof((settings -> 'random_cooldown'::text)) = 'number'::text) AND ((settings ->> 'random_cooldown'::text) ~ '^[0-9]{1,16}$'::text) AND ((((settings ->> 'random_cooldown'::text))::numeric >= (0)::numeric) AND (((settings ->> 'random_cooldown'::text))::numeric <= (10)::numeric)))) AND ((NOT jsonb_exists(settings, 'bored_chance'::text)) OR ((jsonb_typeof((settings -> 'bored_chance'::text)) = 'number'::text) AND ((settings ->> 'bored_chance'::text) ~ '^[0-9]{1,16}$'::text) AND ((((settings ->> 'bored_chance'::text))::numeric >= (1)::numeric) AND (((settings ->> 'bored_chance'::text))::numeric <= (100)::numeric)))) AND ((NOT jsonb_exists(settings, 'quest_comment_chance'::text)) OR ((jsonb_typeof((settings -> 'quest_comment_chance'::text)) = 'number'::text) AND ((settings ->> 'quest_comment_chance'::text) ~ '^[0-9]{1,16}$'::text) AND ((((settings ->> 'quest_comment_chance'::text))::numeric >= (0)::numeric) AND (((settings ->> 'quest_comment_chance'::text))::numeric <= (100)::numeric)))) AND ((NOT jsonb_exists(settings, 'quest_comment_cooldown'::text)) OR ((jsonb_typeof((settings -> 'quest_comment_cooldown'::text)) = 'number'::text) AND ((settings ->> 'quest_comment_cooldown'::text) ~ '^[0-9]{1,16}$'::text) AND ((((settings ->> 'quest_comment_cooldown'::text))::numeric >= (1)::numeric) AND (((settings ->> 'quest_comment_cooldown'::text))::numeric <= (60)::numeric)))) AND ((NOT jsonb_exists(settings, 'book_mode'::text)) OR ((jsonb_typeof((settings -> 'book_mode'::text)) = 'string'::text) AND ((settings ->> 'book_mode'::text) = ANY (ARRAY['auto'::text, 'stop'::text])))) AND ((NOT jsonb_exists(settings, 'prompt_head'::text)) OR ((jsonb_typeof((settings -> 'prompt_head'::text)) = 'string'::text) AND (octet_length((settings ->> 'prompt_head'::text)) <= 2000))) AND ((NOT jsonb_exists(settings, 'goals'::text)) OR ((jsonb_typeof((settings -> 'goals'::text)) = 'string'::text) AND (octet_length((settings ->> 'goals'::text)) <= 1000))) AND ((NOT jsonb_exists(settings, 'oghma_knowledge_tags'::text)) OR ((jsonb_typeof((settings -> 'oghma_knowledge_tags'::text)) = 'string'::text) AND (octet_length((settings ->> 'oghma_knowledge_tags'::text)) <= 500))) AND ((NOT jsonb_exists(settings, 'welcome_prompt'::text)) OR ((jsonb_typeof((settings -> 'welcome_prompt'::text)) = 'string'::text) AND (octet_length((settings ->> 'welcome_prompt'::text)) <= 600))) AND ((NOT jsonb_exists(settings, 'random_prompt'::text)) OR ((jsonb_typeof((settings -> 'random_prompt'::text)) = 'string'::text) AND (octet_length((settings ->> 'random_prompt'::text)) <= 600))) AND ((NOT jsonb_exists(settings, 'bored_prompt'::text)) OR ((jsonb_typeof((settings -> 'bored_prompt'::text)) = 'string'::text) AND (octet_length((settings ->> 'bored_prompt'::text)) <= 600))) AND ((NOT jsonb_exists(settings, 'quest_comment_prompt'::text)) OR ((jsonb_typeof((settings -> 'quest_comment_prompt'::text)) = 'string'::text) AND (octet_length((settings ->> 'quest_comment_prompt'::text)) <= 600)))))
);

-- next
CREATE TABLE core_narrator_checkpoint (
    playthrough_id uuid NOT NULL,
    token uuid NOT NULL,
    parent_token uuid,
    operation_id uuid NOT NULL,
    session_id uuid NOT NULL,
    action text NOT NULL,
    input_digest character(64) NOT NULL,
    manifest jsonb NOT NULL
);

-- next
CREATE TABLE core_narrator_definition (
    playthrough_id uuid NOT NULL,
    narrator_id uuid NOT NULL,
    definition_id uuid NOT NULL,
    settings jsonb NOT NULL
);

-- next
CREATE TABLE core_narrator_diary (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    narrator_id uuid NOT NULL,
    definition_id uuid NOT NULL,
    author_name text NOT NULL,
    last_event_id bigint NOT NULL,
    gamets bigint NOT NULL,
    written_at timestamp with time zone DEFAULT clock_timestamp() NOT NULL,
    body text NOT NULL,
    CONSTRAINT core_narrator_diary_body_check CHECK (((length(body) >= 1) AND (length(body) <= 4000)))
);

-- next
CREATE SEQUENCE core_narrator_diary_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_narrator_diary_id_seq OWNED BY core_narrator_diary.id;

-- next
CREATE TABLE core_narrator_diary_setting (
    playthrough_id uuid NOT NULL,
    narrator_id uuid NOT NULL,
    enabled boolean DEFAULT false NOT NULL,
    revision integer DEFAULT 1 NOT NULL
);

-- next
CREATE TABLE core_narrator_diary_target (
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    token uuid NOT NULL,
    confirmed boolean NOT NULL
);

-- next
CREATE TABLE core_narrator_draft (
    playthrough_id uuid NOT NULL,
    narrator_id uuid NOT NULL,
    revision integer NOT NULL,
    changes jsonb NOT NULL,
    parent_token uuid,
    target_id uuid,
    prepared_token uuid,
    prepared_session uuid,
    applied boolean DEFAULT false NOT NULL,
    next_sync boolean DEFAULT false NOT NULL,
    CONSTRAINT core_narrator_draft_changes_check CHECK ((jsonb_typeof(changes) = 'object'::text)),
    CONSTRAINT core_narrator_draft_check CHECK (((parent_token IS NULL) = (target_id IS NULL))),
    CONSTRAINT core_narrator_draft_check1 CHECK (((prepared_token IS NULL) = (prepared_session IS NULL))),
    CONSTRAINT core_narrator_draft_check2 CHECK (((NOT applied) OR (prepared_token IS NOT NULL)))
);

-- next
CREATE TABLE core_narrator_generation (
    playthrough_id uuid NOT NULL,
    operation_id uuid NOT NULL,
    session_id uuid,
    cancelled boolean DEFAULT false NOT NULL,
    claimed_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_narrator_npc_action (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    action text NOT NULL,
    action_message_id bigint NOT NULL,
    character_id integer NOT NULL,
    narrator_id uuid NOT NULL,
    narrator_name text NOT NULL,
    idea text,
    created_at timestamp(6) with time zone DEFAULT now() NOT NULL,
    CONSTRAINT core_narrator_npc_action_action CHECK ((action = ANY (ARRAY['narrator_teleport_npc'::text, 'narrator_spawn_npc'::text]))),
    CONSTRAINT core_narrator_npc_action_idea CHECK (((idea IS NULL) OR (length(idea) <= 300)))
);

-- next
CREATE SEQUENCE core_narrator_npc_action_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_narrator_npc_action_id_seq OWNED BY core_narrator_npc_action.id;

-- next
CREATE TABLE core_narrator_observed (
    playthrough_id uuid NOT NULL,
    applied jsonb NOT NULL,
    parent_token uuid,
    target_id uuid,
    observed_session uuid,
    selected_id uuid,
    CONSTRAINT core_narrator_observed_types CHECK ((jsonb_typeof(applied) = 'object'::text))
);

-- next
CREATE TABLE core_narrator_quest_comment (
    playthrough_id uuid NOT NULL,
    commented_at timestamp(6) with time zone,
    ticket uuid,
    reserved_at timestamp(6) with time zone
);

-- next
CREATE TABLE core_narrator_quest_occurrence (
    playthrough_id uuid NOT NULL,
    objective_state character varying(9) NOT NULL,
    plugin character varying(255) NOT NULL,
    baseid character varying(8) NOT NULL,
    objective_index integer NOT NULL,
    instance_id bigint NOT NULL,
    seen_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_narrator_quest_occurrence_state CHECK (((objective_state)::text = ANY ((ARRAY['displayed'::character varying, 'completed'::character varying, 'failed'::character varying])::text[])))
);

-- next
CREATE TABLE core_narrator_transcript (
    playthrough_id uuid NOT NULL,
    narrator_id uuid NOT NULL,
    entry_id uuid NOT NULL,
    parent_id uuid,
    role text NOT NULL,
    body text NOT NULL,
    CONSTRAINT core_narrator_transcript_role_check CHECK ((role = ANY (ARRAY['player'::text, 'narrator'::text])))
);

-- next
CREATE TABLE core_narrator_welcome (
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    admitted_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_npc (
    character_id integer NOT NULL,
    canonical_name text NOT NULL,
    npc_favorite integer DEFAULT 0 NOT NULL,
    lock_profile integer DEFAULT 0 NOT NULL,
    prompt_head text,
    npc_static_bio text,
    oghma_knowledge_tags text,
    emote_moods text,
    personality text,
    sentiments jsonb,
    occupation text,
    appearance text,
    skills text,
    speechstyle text,
    goals jsonb,
    voiceid text,
    profile_id integer,
    dynamic_profile integer,
    gamets_last_updated numeric,
    core text,
    base text,
    tags text,
    metadata jsonb,
    extended_data jsonb,
    plugins_data jsonb,
    created_gamets bigint,
    voicefilter text,
    public_summary character varying(240) DEFAULT NULL::character varying,
    public_appearance character varying(480) DEFAULT NULL::character varying,
    background_life_goals text,
    portrait_image_id character varying(36),
    CONSTRAINT core_npc_dynamic_profile_check CHECK (((dynamic_profile IS NULL) OR (dynamic_profile = ANY (ARRAY[0, 1]))))
);

-- next
CREATE TABLE core_npc_actor (
    character_id integer NOT NULL,
    refid character varying(16) NOT NULL,
    plugin text NOT NULL,
    name text,
    gender text,
    race text,
    base_plugin text,
    base_formid character varying(16) DEFAULT NULL::character varying,
    actor_class text,
    template_plugin text,
    template_formid character varying(16) DEFAULT NULL::character varying,
    replaced_character_id integer,
    replaced_name text,
    is_essential boolean,
    is_vampire boolean
);

-- next
CREATE TABLE core_npc_biography_application (
    character_id integer NOT NULL,
    template_id character varying(36) NOT NULL,
    template_revision integer NOT NULL,
    report jsonb NOT NULL,
    CONSTRAINT core_npc_biography_application_template_revision_check CHECK ((template_revision > 0))
);

-- next
CREATE TABLE core_npc_biography_catalog_state (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    identity_digest character(64) NOT NULL,
    placements integer NOT NULL
);

-- next
CREATE TABLE core_npc_biography_import (
    character_id integer NOT NULL,
    npc_name character varying(128) NOT NULL,
    plugin character varying(255) NOT NULL,
    refid character varying(16) NOT NULL,
    base_plugin text,
    base_formid character varying(16) DEFAULT NULL::character varying,
    catalog_digest character varying(64) NOT NULL,
    filled jsonb NOT NULL,
    kept jsonb NOT NULL,
    imported_at timestamp(0) without time zone NOT NULL,
    match_report jsonb,
    CONSTRAINT core_npc_biography_import_columns CHECK (((jsonb_typeof(filled) = 'array'::text) AND (jsonb_typeof(kept) = 'array'::text))),
    CONSTRAINT core_npc_biography_import_digest CHECK (((catalog_digest)::text ~ '^[0-9a-f]{64}$'::text))
);

-- next
CREATE TABLE core_npc_biography_name (
    npc_name text NOT NULL,
    race text,
    reason text,
    fields jsonb NOT NULL
);

-- next
CREATE TABLE core_npc_biography_request (
    character_id integer NOT NULL,
    playthrough_id uuid NOT NULL,
    requested_at timestamp(0) with time zone DEFAULT now() NOT NULL,
    forced boolean DEFAULT false NOT NULL
);

-- next
CREATE TABLE core_npc_biography_stock (
    plugin text NOT NULL,
    refid text NOT NULL,
    base_plugin text NOT NULL,
    base_formid text NOT NULL,
    npc_name text NOT NULL,
    race text NOT NULL
);

-- next
CREATE TABLE core_npc_biography_template (
    id character varying(36) NOT NULL,
    name character varying(128) NOT NULL,
    name_key character varying(128) NOT NULL,
    target_key character varying(64) DEFAULT NULL::character varying,
    revision integer NOT NULL,
    enabled integer NOT NULL,
    deleted integer NOT NULL,
    document jsonb NOT NULL,
    origin text DEFAULT 'manual'::text NOT NULL,
    CONSTRAINT core_npc_bio_template_flags CHECK (((enabled = ANY (ARRAY[0, 1])) AND (deleted = ANY (ARRAY[0, 1])))),
    CONSTRAINT core_npc_bio_template_revision CHECK ((revision > 0)),
    CONSTRAINT core_npc_biography_template_origin_check CHECK ((origin = ANY (ARRAY['manual'::text, 'import'::text])))
);

-- next
ALTER TABLE core_npc ALTER COLUMN character_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_npc_character_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_npc_custom (
    character_id integer NOT NULL,
    custom text NOT NULL,
    CONSTRAINT core_npc_custom_text CHECK (((btrim(custom) <> ''::text) AND (char_length(custom) <= 4000)))
);

-- next
CREATE TABLE core_npc_diary (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    source text NOT NULL,
    status text NOT NULL,
    gamets bigint NOT NULL,
    gametm bigint DEFAULT 0 NOT NULL,
    text text,
    location_id bigint,
    run_id bigint,
    connector_id integer,
    operation_id uuid,
    wait_id uuid,
    wait_event_id bigint,
    session_id uuid,
    consent_id uuid,
    destination_digest character(64) DEFAULT NULL::bpchar,
    source_digest character(64) DEFAULT NULL::bpchar,
    source_event_ids jsonb,
    source_count integer,
    first_event_id bigint,
    last_event_id bigint,
    started_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    written_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    CONSTRAINT core_npc_diary_automatic CHECK (((source <> ALL (ARRAY['after_wait'::text, 'after_sleep'::text])) OR ((wait_id IS NOT NULL) AND (wait_event_id IS NOT NULL) AND (session_id IS NOT NULL) AND (consent_id IS NOT NULL) AND (destination_digest ~ '^[0-9a-f]{64}$'::text) AND (source_digest ~ '^[0-9a-f]{64}$'::text) AND (jsonb_typeof(source_event_ids) = 'array'::text) AND (jsonb_array_length(source_event_ids) = source_count) AND ((source_count >= 1) AND (source_count <= 60)) AND (last_event_id IS NOT NULL) AND (operation_id IS NULL) AND (run_id IS NULL)))),
    CONSTRAINT core_npc_diary_background_life CHECK (((source <> 'background_life'::text) OR ((status = 'written'::text) AND (operation_id IS NULL) AND (wait_id IS NULL) AND (source_digest IS NULL) AND (source_event_ids IS NULL)))),
    CONSTRAINT core_npc_diary_requested CHECK (((source <> 'requested'::text) OR ((status = ANY (ARRAY['running'::text, 'written'::text])) AND (operation_id IS NOT NULL) AND (source_digest ~ '^[0-9a-f]{64}$'::text) AND (jsonb_typeof(source_event_ids) = 'array'::text) AND (jsonb_array_length(source_event_ids) = source_count) AND ((source_count >= 1) AND (source_count <= 60)) AND (first_event_id IS NOT NULL) AND (last_event_id IS NOT NULL) AND (wait_id IS NULL) AND (run_id IS NULL)))),
    CONSTRAINT core_npc_diary_source CHECK ((source = ANY (ARRAY['requested'::text, 'after_wait'::text, 'after_sleep'::text, 'background_life'::text]))),
    CONSTRAINT core_npc_diary_status CHECK ((((status = 'running'::text) AND (text IS NULL) AND (written_at IS NULL)) OR ((status = 'failed'::text) AND (source = ANY (ARRAY['after_wait'::text, 'after_sleep'::text])) AND (text IS NULL) AND (written_at IS NOT NULL)) OR ((status = 'written'::text) AND (text IS NOT NULL) AND (length(text) >= 1) AND (written_at IS NOT NULL)))),
    CONSTRAINT core_npc_diary_text CHECK (((source = 'background_life'::text) OR (text IS NULL) OR (length(text) <= 4000))),
    CONSTRAINT core_npc_diary_time CHECK (((gamets >= 0) AND (gametm >= 0)))
);

-- next
CREATE SEQUENCE core_npc_diary_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_npc_diary_id_seq OWNED BY core_npc_diary.id;

-- next
CREATE TABLE core_npc_dynamic_profile_history (
    copy_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    updated_gamets bigint NOT NULL,
    state_hash text NOT NULL,
    state jsonb NOT NULL,
    created_at timestamp(0) with time zone DEFAULT now() NOT NULL,
    CONSTRAINT core_npc_dynamic_profile_history_gamets CHECK ((updated_gamets >= 0))
);

-- next
CREATE SEQUENCE core_npc_dynamic_profile_history_copy_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_npc_dynamic_profile_history_copy_id_seq OWNED BY core_npc_dynamic_profile_history.copy_id;

-- next
CREATE TABLE core_npc_faction (
    character_id integer NOT NULL,
    faction_id integer NOT NULL,
    faction_rank smallint DEFAULT 0 NOT NULL,
    is_crime boolean DEFAULT false NOT NULL
);

-- next
CREATE TABLE core_npc_greeting (
    greeting_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    speaker_rid text NOT NULL,
    anchor_key text NOT NULL,
    anchor_gamets bigint NOT NULL,
    gamets bigint NOT NULL,
    gametm bigint NOT NULL,
    request_id text NOT NULL,
    session_id uuid NOT NULL,
    chain_id uuid NOT NULL,
    status text NOT NULL,
    leased_until timestamp(6) with time zone NOT NULL,
    created_at timestamp(6) with time zone DEFAULT now() NOT NULL,
    CONSTRAINT core_npc_greeting_anchor_gamets CHECK ((anchor_gamets >= 0)),
    CONSTRAINT core_npc_greeting_character CHECK ((character_id >= 1)),
    CONSTRAINT core_npc_greeting_gametm CHECK ((gametm >= 0)),
    CONSTRAINT core_npc_greeting_gamets CHECK ((gamets >= 0)),
    CONSTRAINT core_npc_greeting_status CHECK ((status = ANY (ARRAY['leased'::text, 'played'::text, 'interrupted'::text, 'released'::text])))
);

-- next
CREATE SEQUENCE core_npc_greeting_greeting_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_npc_greeting_greeting_id_seq OWNED BY core_npc_greeting.greeting_id;

-- next
CREATE TABLE core_npc_history (
    character_id integer NOT NULL,
    saved_gamets bigint NOT NULL,
    state_hash text NOT NULL,
    state jsonb NOT NULL
);

-- next
CREATE TABLE core_npc_perception (
    playthrough_id character varying(36) NOT NULL,
    character_id integer NOT NULL,
    session_id character varying(64) NOT NULL,
    gamets bigint NOT NULL,
    cell text,
    tags jsonb DEFAULT '[]'::jsonb NOT NULL,
    scanned_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    pov_text text,
    pov_gamets bigint,
    pov_described_at timestamp(6) with time zone,
    pov_image_id character varying(36),
    noticed jsonb DEFAULT '{}'::jsonb NOT NULL
);

-- next
CREATE TABLE core_npc_plan (
    plan_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id bigint,
    status text NOT NULL,
    cursor integer DEFAULT 0 NOT NULL,
    steps jsonb NOT NULL,
    session_id uuid,
    created_gamets bigint NOT NULL,
    origin text NOT NULL,
    reason text,
    release jsonb,
    revision integer DEFAULT 1 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    kind text DEFAULT 'plan'::text NOT NULL,
    name text,
    program jsonb,
    threads jsonb,
    vars jsonb,
    checkpoints jsonb,
    actors bigint[] DEFAULT '{}'::bigint[] NOT NULL,
    executed integer DEFAULT 0 NOT NULL,
    CONSTRAINT core_npc_plan_kind_check CHECK ((kind = ANY (ARRAY['plan'::text, 'script'::text]))),
    CONSTRAINT core_npc_plan_status_check CHECK ((status = ANY (ARRAY['active'::text, 'completed'::text, 'failed'::text, 'cancelled'::text, 'rewound'::text])))
);

-- next
CREATE TABLE core_npc_private_thought (
    event_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    request_id text NOT NULL,
    owner_character_id integer NOT NULL,
    owner_name text NOT NULL,
    thought text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_npc_private_thought_owner_check CHECK (((owner_character_id > 0) AND (owner_name <> ''::text) AND (request_id <> ''::text))),
    CONSTRAINT core_npc_private_thought_text_check CHECK (((char_length(thought) >= 1) AND (char_length(thought) <= 600)))
);

-- next
CREATE TABLE core_npc_profile_revision (
    revision_id integer NOT NULL,
    character_id integer NOT NULL,
    profile jsonb NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_npc_profile_revision_profile CHECK ((jsonb_typeof(profile) = 'object'::text))
);

-- next
ALTER TABLE core_npc_profile_revision ALTER COLUMN revision_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_npc_profile_revision_revision_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_npc_profile_rule (
    id integer NOT NULL,
    label character varying(100) NOT NULL,
    enabled boolean DEFAULT true NOT NULL,
    priority integer DEFAULT 0 NOT NULL,
    profile_id integer,
    race character varying(128),
    gender character varying(6),
    actor_class character varying(128),
    plugin character varying(255),
    local_formid character varying(8),
    faction character varying(255) DEFAULT NULL::character varying,
    CONSTRAINT core_npc_profile_rule_actor_class_check CHECK ((btrim((actor_class)::text) <> ''::text)),
    CONSTRAINT core_npc_profile_rule_check CHECK (((local_formid IS NULL) OR ((plugin IS NOT NULL) AND ((local_formid)::text ~ '^[0-9A-F]{8}$'::text)))),
    CONSTRAINT core_npc_profile_rule_faction_check CHECK ((btrim((faction)::text) <> ''::text)),
    CONSTRAINT core_npc_profile_rule_gender_check CHECK (((gender)::text = ANY ((ARRAY['female'::character varying, 'male'::character varying])::text[]))),
    CONSTRAINT core_npc_profile_rule_has_matcher CHECK ((COALESCE(race, gender, actor_class, plugin, faction) IS NOT NULL)),
    CONSTRAINT core_npc_profile_rule_label_check CHECK ((btrim((label)::text) <> ''::text)),
    CONSTRAINT core_npc_profile_rule_plugin_check CHECK (((plugin)::text ~ '^[^/]+\.(esm|esp|esl)$'::text)),
    CONSTRAINT core_npc_profile_rule_race_check CHECK ((btrim((race)::text) <> ''::text))
);

-- next
CREATE SEQUENCE core_npc_profile_rule_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_npc_profile_rule_id_seq OWNED BY core_npc_profile_rule.id;

-- next
CREATE TABLE core_npc_runtime (
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    state_hash text NOT NULL,
    state jsonb NOT NULL
);

-- next
CREATE TABLE core_npc_runtime_history (
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    saved_gamets bigint NOT NULL,
    state_hash text NOT NULL,
    state jsonb NOT NULL
);

-- next
CREATE TABLE core_npc_schedule (
    schedule_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    revision bigint NOT NULL,
    name text NOT NULL,
    kind character varying(8) NOT NULL,
    destination_location_id bigint NOT NULL,
    destination_key text NOT NULL,
    arrive_minute smallint NOT NULL,
    travel_minutes smallint NOT NULL,
    duration_minutes smallint NOT NULL,
    enabled boolean NOT NULL,
    origin text DEFAULT 'author'::text NOT NULL,
    recurrence character varying(100) DEFAULT 'daily'::character varying NOT NULL,
    meeting character varying(8),
    meeting_outcome character varying(12),
    meeting_outcome_at bigint,
    meet_partner_id integer,
    meet_link uuid,
    CONSTRAINT core_npc_schedule_arrive_minute_check CHECK (((arrive_minute >= 0) AND (arrive_minute <= 1439))),
    CONSTRAINT core_npc_schedule_character_id_check CHECK ((character_id > 0)),
    CONSTRAINT core_npc_schedule_destination_location_id_check CHECK ((destination_location_id > 0)),
    CONSTRAINT core_npc_schedule_duration_minutes_check CHECK (((duration_minutes >= 1) AND (duration_minutes <= 1440))),
    CONSTRAINT core_npc_schedule_kind_check CHECK (((kind)::text = ANY ((ARRAY['visit'::character varying, 'stay'::character varying])::text[]))),
    CONSTRAINT core_npc_schedule_meet_link_check CHECK ((((meet_link IS NULL) AND (meet_partner_id IS NULL) AND ((meeting)::text IS DISTINCT FROM 'npc'::text)) OR ((meet_link IS NOT NULL) AND (meet_partner_id IS NOT NULL) AND (NOT ((meeting)::text IS DISTINCT FROM 'npc'::text)) AND (meet_partner_id <> character_id)))),
    CONSTRAINT core_npc_schedule_meeting_check CHECK (((meeting IS NULL) OR (((meeting)::text = ANY ((ARRAY['player'::character varying, 'npc'::character varying])::text[])) AND ((kind)::text = 'stay'::text) AND ((recurrence)::text ~~ 'once:%'::text)))),
    CONSTRAINT core_npc_schedule_meeting_outcome_check CHECK ((((meeting_outcome IS NULL) AND (meeting_outcome_at IS NULL)) OR ((meeting IS NOT NULL) AND (meeting_outcome IS NOT NULL) AND (meeting_outcome_at IS NOT NULL) AND ((meeting_outcome)::text = ANY ((ARRAY['met'::character varying, 'no_show'::character varying, 'npc_missed'::character varying])::text[])) AND (meeting_outcome_at >= 0)))),
    CONSTRAINT core_npc_schedule_name_check CHECK (((char_length(name) >= 1) AND (char_length(name) <= 80))),
    CONSTRAINT core_npc_schedule_origin_check CHECK ((origin = ANY (ARRAY['author'::text, 'dialogue'::text, 'background'::text]))),
    CONSTRAINT core_npc_schedule_revision_check CHECK ((revision >= 1)),
    CONSTRAINT core_npc_schedule_span_check CHECK (((travel_minutes + duration_minutes) <= 1440)),
    CONSTRAINT core_npc_schedule_travel_minutes_check CHECK (((travel_minutes >= 0) AND (travel_minutes <= 720)))
);

-- next
CREATE TABLE core_npc_schedule_execution (
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    execution jsonb NOT NULL,
    character_id integer GENERATED ALWAYS AS (COALESCE((((execution -> 'occurrence'::text) ->> 'character_id'::text))::integer, 0)) STORED NOT NULL
);

-- next
CREATE TABLE core_npc_schedule_occurrence (
    occurrence_id bigint NOT NULL,
    token uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    schedule_id bigint NOT NULL,
    revision bigint NOT NULL,
    day bigint NOT NULL,
    kind character varying(8) NOT NULL,
    destination_location_id bigint NOT NULL,
    destination_key text NOT NULL,
    travel_starts_at bigint NOT NULL,
    arrives_at bigint NOT NULL,
    ends_at bigint NOT NULL,
    claimed_at bigint NOT NULL,
    state character varying(10) NOT NULL,
    defer_reason character varying(16),
    deferred_at bigint,
    dispatched_at bigint,
    dispatch_session uuid,
    arrived_at bigint,
    cancel_reason character varying(16),
    seen_at bigint,
    left_at bigint,
    follower_at bigint,
    reach_refused_at bigint,
    CONSTRAINT core_npc_schedule_occurrence_arrived_check CHECK (((((state)::text = 'arrived'::text) = (arrived_at IS NOT NULL)) AND ((arrived_at IS NULL) OR ((dispatched_at IS NOT NULL) AND ((arrived_at >= dispatched_at) AND (arrived_at <= (ends_at - 1))))))),
    CONSTRAINT core_npc_schedule_occurrence_cancel_reason_check CHECK (((cancel_reason)::text = ANY ((ARRAY['superseded'::character varying, 'rewound'::character varying])::text[]))),
    CONSTRAINT core_npc_schedule_occurrence_cancelled_check CHECK ((((state)::text = 'cancelled'::text) = (cancel_reason IS NOT NULL))),
    CONSTRAINT core_npc_schedule_occurrence_character_id_check CHECK ((character_id > 0)),
    CONSTRAINT core_npc_schedule_occurrence_day_check CHECK ((day >= 0)),
    CONSTRAINT core_npc_schedule_occurrence_defer_reason_check CHECK (((defer_reason)::text = ANY ((ARRAY['not_loaded'::character varying, 'in_combat'::character varying, 'in_dialogue'::character varying])::text[]))),
    CONSTRAINT core_npc_schedule_occurrence_deferred_check CHECK ((((defer_reason IS NULL) = (deferred_at IS NULL)) AND (((state)::text <> 'deferred'::text) OR (defer_reason IS NOT NULL)) AND ((deferred_at IS NULL) OR ((deferred_at >= claimed_at) AND (deferred_at <= (ends_at - 1)))) AND (((state)::text <> 'deferred'::text) OR (dispatched_at IS NULL)))),
    CONSTRAINT core_npc_schedule_occurrence_destination_location_id_check CHECK ((destination_location_id > 0)),
    CONSTRAINT core_npc_schedule_occurrence_dispatched_check CHECK ((((dispatched_at IS NULL) = (dispatch_session IS NULL)) AND (((state)::text <> ALL ((ARRAY['dispatched'::character varying, 'arrived'::character varying])::text[])) OR (dispatched_at IS NOT NULL)) AND ((dispatched_at IS NULL) OR ((dispatched_at >= GREATEST(claimed_at, deferred_at)) AND (dispatched_at <= (ends_at - 1)))))),
    CONSTRAINT core_npc_schedule_occurrence_kind_check CHECK (((kind)::text = ANY ((ARRAY['visit'::character varying, 'stay'::character varying])::text[]))),
    CONSTRAINT core_npc_schedule_occurrence_revision_check CHECK ((revision >= 1)),
    CONSTRAINT core_npc_schedule_occurrence_schedule_id_check CHECK ((schedule_id > 0)),
    CONSTRAINT core_npc_schedule_occurrence_state_check CHECK (((state)::text = ANY ((ARRAY['reserved'::character varying, 'deferred'::character varying, 'dispatched'::character varying, 'arrived'::character varying, 'missed'::character varying, 'cancelled'::character varying])::text[]))),
    CONSTRAINT core_npc_schedule_occurrence_travel_starts_at_check CHECK ((travel_starts_at >= 0)),
    CONSTRAINT core_npc_schedule_occurrence_window_check CHECK (((travel_starts_at <= arrives_at) AND (arrives_at < ends_at) AND (claimed_at >= travel_starts_at) AND (claimed_at < ends_at)))
);

-- next
ALTER TABLE core_npc_schedule_occurrence ALTER COLUMN occurrence_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_npc_schedule_occurrence_occurrence_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_npc_schedule_save_mark (
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    outcomes jsonb NOT NULL,
    routines jsonb DEFAULT '[]'::jsonb NOT NULL
);

-- next
ALTER TABLE core_npc_schedule ALTER COLUMN schedule_id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME core_npc_schedule_schedule_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_npc_script_def (
    def_id uuid NOT NULL,
    name text NOT NULL,
    description text DEFAULT ''::text NOT NULL,
    params jsonb DEFAULT '[]'::jsonb NOT NULL,
    program jsonb NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    plugin_id text,
    plugin_hidden boolean DEFAULT false NOT NULL,
    plugin_runtime boolean DEFAULT false NOT NULL
);

-- next
CREATE TABLE core_npc_script_trigger (
    trigger_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    def_id uuid NOT NULL,
    event text NOT NULL,
    filter jsonb DEFAULT '{}'::jsonb NOT NULL,
    args jsonb DEFAULT '{}'::jsonb NOT NULL,
    once boolean DEFAULT false NOT NULL,
    cooldown_minutes integer DEFAULT 0 NOT NULL,
    status text DEFAULT 'active'::text NOT NULL,
    state jsonb DEFAULT '{}'::jsonb NOT NULL,
    fired integer DEFAULT 0 NOT NULL,
    last_fired_gamets bigint,
    last_result text,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    plugin_id text,
    plugin_key text,
    plugin_hidden boolean DEFAULT false NOT NULL,
    history jsonb DEFAULT '[]'::jsonb NOT NULL,
    added_by text DEFAULT 'assistant'::text NOT NULL,
    CONSTRAINT core_npc_script_trigger_added_by_check CHECK ((added_by = ANY (ARRAY['assistant'::text, 'player'::text]))),
    CONSTRAINT core_npc_script_trigger_event_check CHECK ((event = ANY (ARRAY['enter'::text, 'time'::text, 'combat_start'::text, 'combat_end'::text, 'sees'::text, 'dialogue'::text, 'event'::text, 'memory'::text, 'diary'::text, 'script_finished'::text]))),
    CONSTRAINT core_npc_script_trigger_status_check CHECK ((status = ANY (ARRAY['active'::text, 'spent'::text, 'off'::text])))
);

-- next
CREATE TABLE core_npc_sentiment_recalculation (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    source_character_id integer NOT NULL,
    target_kind text NOT NULL,
    target_character_id integer,
    cursor_event_id bigint,
    cursor_diary_id bigint,
    state jsonb NOT NULL,
    evaluations integer DEFAULT 0 NOT NULL,
    requests integer DEFAULT 0 NOT NULL,
    estimated_evaluations integer,
    estimated_requests integer,
    requested_at timestamp with time zone DEFAULT now() NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT core_npc_sentiment_recalculation_counts_check CHECK (((evaluations >= 0) AND (requests >= 0))),
    CONSTRAINT core_npc_sentiment_recalculation_state_check CHECK ((jsonb_typeof(state) = 'object'::text)),
    CONSTRAINT core_npc_sentiment_recalculation_target_check CHECK ((((target_kind = 'player'::text) AND (target_character_id IS NULL)) OR ((target_kind = 'npc'::text) AND (target_character_id IS NOT NULL) AND (target_character_id <> source_character_id))))
);

-- next
COMMENT ON TABLE core_npc_sentiment_recalculation IS 'Pending recalculation of one directed sentiment pair; the sentiments worker advances it and replaces the snapshots when done.';

-- next
CREATE SEQUENCE core_npc_sentiment_recalculation_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_npc_sentiment_recalculation_id_seq OWNED BY core_npc_sentiment_recalculation.id;

-- next
CREATE TABLE core_npc_sentiment_snapshot (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    source_character_id integer NOT NULL,
    target_kind text NOT NULL,
    target_character_id integer,
    cursor_gamets bigint NOT NULL,
    cursor_gametm bigint DEFAULT 0 NOT NULL,
    cursor_event_id bigint,
    cursor_diary_id bigint,
    state jsonb NOT NULL,
    vector jsonb NOT NULL,
    labels jsonb NOT NULL,
    evaluations integer DEFAULT 0 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT core_npc_sentiment_snapshot_cursor_check CHECK (((cursor_event_id IS NOT NULL) OR (cursor_diary_id IS NOT NULL))),
    CONSTRAINT core_npc_sentiment_snapshot_evaluations_check CHECK ((evaluations >= 0)),
    CONSTRAINT core_npc_sentiment_snapshot_json_check CHECK (((jsonb_typeof(state) = 'object'::text) AND (jsonb_typeof(vector) = 'object'::text) AND (jsonb_typeof(labels) = 'array'::text))),
    CONSTRAINT core_npc_sentiment_snapshot_target_check CHECK ((((target_kind = 'player'::text) AND (target_character_id IS NULL)) OR ((target_kind = 'npc'::text) AND (target_character_id IS NOT NULL) AND (target_character_id <> source_character_id))))
);

-- next
COMMENT ON TABLE core_npc_sentiment_snapshot IS 'Sentiment vector, labels and engine state of one directed pair after a sentiments worker run; cascades from its cursor event or diary.';

-- next
CREATE SEQUENCE core_npc_sentiment_snapshot_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_npc_sentiment_snapshot_id_seq OWNED BY core_npc_sentiment_snapshot.id;

-- next
CREATE TABLE core_npc_task (
    task_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    character_id integer NOT NULL,
    format_version smallint DEFAULT 1 NOT NULL,
    kind text NOT NULL,
    reminder_text text,
    destination_plugin text,
    destination_baseid text,
    authored_state text DEFAULT 'assigned'::text NOT NULL,
    revision bigint NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_npc_task_character CHECK ((character_id >= 1)),
    CONSTRAINT core_npc_task_format CHECK ((format_version = 1)),
    CONSTRAINT core_npc_task_kind CHECK ((((kind = 'reminder'::text) AND (reminder_text IS NOT NULL) AND ((char_length(reminder_text) >= 1) AND (char_length(reminder_text) <= 500)) AND (destination_plugin IS NULL) AND (destination_baseid IS NULL)) OR ((kind = 'destination'::text) AND (reminder_text IS NULL) AND (destination_plugin IS NOT NULL) AND (destination_plugin <> ''::text) AND (destination_baseid IS NOT NULL) AND (destination_baseid <> ''::text)))),
    CONSTRAINT core_npc_task_revision CHECK ((revision >= 1)),
    CONSTRAINT core_npc_task_state CHECK ((authored_state = ANY (ARRAY['assigned'::text, 'withdrawn'::text])))
);

-- next
CREATE TABLE core_npc_task_destination_run (
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    run jsonb NOT NULL
);

-- next
CREATE TABLE core_npc_task_progress (
    task_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    progress_seq bigint NOT NULL,
    state text NOT NULL,
    definition_revision bigint NOT NULL,
    marked_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_npc_task_progress_revision CHECK ((definition_revision >= 1)),
    CONSTRAINT core_npc_task_progress_seq_check CHECK ((progress_seq >= 1)),
    CONSTRAINT core_npc_task_progress_state CHECK ((state = 'completed'::text))
);

-- next
CREATE SEQUENCE core_npc_task_progress_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_npc_task_progress_seq OWNED BY core_npc_task_progress.progress_seq;

-- next
CREATE TABLE core_npc_task_save_mark (
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    progress_watermark bigint NOT NULL,
    CONSTRAINT core_npc_task_save_mark_watermark CHECK ((progress_watermark >= 0))
);

-- next
CREATE TABLE core_npc_trigger_happening (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    event text NOT NULL,
    payload jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL
);

-- next
CREATE SEQUENCE core_npc_trigger_happening_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_npc_trigger_happening_id_seq OWNED BY core_npc_trigger_happening.id;

-- next
CREATE TABLE core_oghma_article (
    topic text NOT NULL,
    aliases text DEFAULT ''::text NOT NULL,
    retrieval_phrases text DEFAULT ''::text NOT NULL,
    basic_text text DEFAULT ''::text NOT NULL,
    basic_tags text DEFAULT ''::text NOT NULL,
    advanced_text text DEFAULT ''::text NOT NULL,
    advanced_tags text DEFAULT ''::text NOT NULL,
    keywords text DEFAULT ''::text NOT NULL,
    category text DEFAULT ''::text NOT NULL,
    catalog_version text NOT NULL,
    row_sha256 character varying(64) NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_oghma_audit (
    slot smallint NOT NULL,
    id bigint NOT NULL,
    request_id uuid NOT NULL,
    created_at timestamp with time zone DEFAULT clock_timestamp() NOT NULL,
    status character varying(20) NOT NULL,
    routing_outcome character varying(20) NOT NULL,
    topics jsonb NOT NULL,
    CONSTRAINT core_oghma_audit_slot_check CHECK (((slot >= 0) AND (slot <= 999))),
    CONSTRAINT core_oghma_audit_topics_check CHECK (((jsonb_typeof(topics) = 'array'::text) AND (jsonb_array_length(topics) <= 200)))
);

-- next
CREATE SEQUENCE core_oghma_audit_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
CREATE TABLE core_oghma_catalog_state (
    id smallint NOT NULL,
    catalog_version text,
    articles_sha256 character varying(64) DEFAULT NULL::character varying,
    manifest_sha256 character varying(64) DEFAULT NULL::character varying,
    row_count integer,
    imported_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    supplements jsonb DEFAULT '{}'::jsonb NOT NULL,
    CONSTRAINT core_oghma_catalog_state_single_check CHECK ((id = 1))
);

-- next
CREATE TABLE core_oghma_custom (
    topic text NOT NULL,
    kind text NOT NULL,
    source text NOT NULL,
    basic_text text,
    basic_tags text,
    advanced_text text,
    advanced_tags text,
    provenance jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    plugin_id text,
    CONSTRAINT core_oghma_custom_kind_check CHECK ((kind = ANY (ARRAY['addition'::text, 'custom_only'::text]))),
    CONSTRAINT core_oghma_custom_source_check CHECK ((source = ANY (ARRAY['manual'::text, 'import'::text, 'legacy'::text])))
);

-- next
CREATE TABLE core_oghma_gameplay_contact (
    playthrough_id uuid NOT NULL,
    a_character_id integer NOT NULL,
    b_character_id integer NOT NULL,
    kind text NOT NULL,
    game_day bigint NOT NULL,
    source_event_id bigint NOT NULL,
    CONSTRAINT core_oghma_gameplay_contact_day CHECK ((game_day >= 0)),
    CONSTRAINT core_oghma_gameplay_contact_kind CHECK ((kind = ANY (ARRAY['talk'::text, 'party'::text]))),
    CONSTRAINT core_oghma_gameplay_contact_pair CHECK (((a_character_id > 0) AND (a_character_id < b_character_id)))
);

-- next
CREATE TABLE core_oghma_gameplay_state (
    playthrough_id uuid NOT NULL,
    last_event_id bigint DEFAULT 0 NOT NULL,
    last_milestone_id bigint DEFAULT 0 NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    last_bgl_encounter_id bigint DEFAULT 0 NOT NULL,
    last_bgl_letter_id bigint DEFAULT 0 NOT NULL,
    last_party jsonb DEFAULT '[]'::jsonb NOT NULL,
    CONSTRAINT core_oghma_gameplay_state_bgl_cursor CHECK (((last_bgl_encounter_id >= 0) AND (last_bgl_letter_id >= 0) AND (jsonb_typeof(last_party) = 'array'::text))),
    CONSTRAINT core_oghma_gameplay_state_cursor CHECK (((last_event_id >= 0) AND (last_milestone_id >= 0)))
);

-- next
CREATE TABLE core_oghma_reader_tags (
    topic text NOT NULL,
    tags text NOT NULL,
    catalog_version text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_oghma_rumor_scan (
    playthrough_id uuid NOT NULL,
    game_day bigint NOT NULL,
    event_id bigint NOT NULL,
    rumors smallint DEFAULT 0 NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_oghma_rumor_scan_rumors CHECK (((rumors >= 0) AND (game_day >= 0)))
);

-- next
CREATE TABLE core_oghma_subject (
    plugin text NOT NULL,
    formid character varying(8) NOT NULL,
    topic text NOT NULL,
    origin text NOT NULL,
    catalog_version text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_oghma_subject_formid_check CHECK (((formid)::text ~ '^[0-9A-F]{8}$'::text)),
    CONSTRAINT core_oghma_subject_origin_check CHECK ((origin = 'package'::text)),
    CONSTRAINT core_oghma_subject_plugin_check CHECK (((plugin <> ''::text) AND (plugin = lower(plugin))))
);

-- next
CREATE TABLE core_oghma_update (
    update_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    milestone_id bigint,
    gamets bigint NOT NULL,
    gametm bigint NOT NULL,
    topic text NOT NULL,
    basic_text text,
    basic_tags text,
    advanced_text text,
    advanced_tags text,
    source text NOT NULL,
    rule_id text,
    append_index smallint DEFAULT 0 NOT NULL,
    status text DEFAULT 'active'::text NOT NULL,
    provenance jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    gameplay_kind text,
    audience_tags text,
    parent_update_id bigint,
    source_event_id bigint,
    expires_gamets bigint,
    CONSTRAINT core_oghma_update_content CHECK (((COALESCE(basic_text, basic_tags, advanced_text, advanced_tags, audience_tags) IS NOT NULL) OR ((gameplay_kind = 'renew'::text) AND (expires_gamets IS NOT NULL)))),
    CONSTRAINT core_oghma_update_gameplay CHECK ((COALESCE(
CASE source
    WHEN 'gameplay'::text THEN (gameplay_kind = ANY (ARRAY['knows'::text, 'fact'::text, 'spread'::text, 'renew'::text]))
    WHEN 'manual'::text THEN ((gameplay_kind IS NULL) OR (gameplay_kind = 'fact'::text))
    ELSE (gameplay_kind IS NULL)
END, false) AND (COALESCE((gameplay_kind = ANY (ARRAY['spread'::text, 'renew'::text])), false) = (parent_update_id IS NOT NULL)) AND ((gameplay_kind IS NOT NULL) OR ((audience_tags IS NULL) AND (source_event_id IS NULL))))),
    CONSTRAINT core_oghma_update_provenance CHECK ((jsonb_typeof(provenance) = 'object'::text)),
    CONSTRAINT core_oghma_update_rule CHECK (((source = 'rule'::text) = ((rule_id IS NOT NULL) AND (milestone_id IS NOT NULL)))),
    CONSTRAINT core_oghma_update_source CHECK ((source = ANY (ARRAY['rule'::text, 'manual'::text, 'model'::text, 'gameplay'::text]))),
    CONSTRAINT core_oghma_update_status CHECK ((status = ANY (ARRAY['active'::text, 'suppressed'::text, 'pending'::text]))),
    CONSTRAINT core_oghma_update_time CHECK (((gamets >= 0) AND (gametm >= 0)))
);

-- next
CREATE TABLE core_oghma_update_rule (
    rule_id text NOT NULL,
    rule jsonb NOT NULL,
    status text DEFAULT 'active'::text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    origin text DEFAULT 'manual'::text NOT NULL,
    CONSTRAINT core_oghma_update_rule_object CHECK (((jsonb_typeof(rule) = 'object'::text) AND ((rule ->> 'id'::text) = rule_id))),
    CONSTRAINT core_oghma_update_rule_origin CHECK ((origin = ANY (ARRAY['manual'::text, 'import'::text]))),
    CONSTRAINT core_oghma_update_rule_status CHECK ((status = ANY (ARRAY['active'::text, 'disabled'::text])))
);

-- next
CREATE SEQUENCE core_oghma_update_update_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_oghma_update_update_id_seq OWNED BY core_oghma_update.update_id;

-- next
CREATE TABLE core_physical_observation (
    id bigint NOT NULL,
    character_id integer,
    other_character_id integer,
    kind text NOT NULL,
    gamets bigint NOT NULL,
    gametm bigint NOT NULL,
    payload jsonb NOT NULL,
    context_event_id bigint NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_physical_observation_kind CHECK ((kind = ANY (ARRAY['item_transfer'::text, 'equip_change'::text])))
);

-- next
CREATE SEQUENCE core_physical_observation_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_physical_observation_id_seq OWNED BY core_physical_observation.id;

-- next
CREATE TABLE core_player_diary (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    scope_key text NOT NULL,
    trigger_kind text NOT NULL,
    trigger_event_id bigint,
    operation_id uuid NOT NULL,
    status text NOT NULL,
    settings_revision bigint NOT NULL,
    connector_id integer,
    source_digest character(64) NOT NULL,
    source_event_ids jsonb NOT NULL,
    source_count integer NOT NULL,
    last_event_id bigint NOT NULL,
    gamets bigint NOT NULL,
    gametm bigint NOT NULL,
    text text,
    started_at timestamp(6) with time zone NOT NULL,
    written_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    CONSTRAINT core_player_diary_digest CHECK ((source_digest ~ '^[0-9a-f]{64}$'::text)),
    CONSTRAINT core_player_diary_sources CHECK (((jsonb_typeof(source_event_ids) = 'array'::text) AND (jsonb_array_length(source_event_ids) = source_count) AND ((source_count >= 0) AND (source_count <= 30)))),
    CONSTRAINT core_player_diary_status CHECK ((status = ANY (ARRAY['running'::text, 'written'::text]))),
    CONSTRAINT core_player_diary_text CHECK ((((status = 'running'::text) AND (text IS NULL) AND (written_at IS NULL)) OR ((status = 'written'::text) AND (text IS NOT NULL) AND ((length(text) >= 1) AND (length(text) <= 4000)) AND (written_at IS NOT NULL)))),
    CONSTRAINT core_player_diary_time CHECK (((gamets >= 0) AND (gametm >= 0))),
    CONSTRAINT core_player_diary_trigger CHECK ((((trigger_kind = 'manual'::text) AND (trigger_event_id IS NULL) AND (source_count >= 1)) OR ((trigger_kind = ANY (ARRAY['sleep'::text, 'wait'::text])) AND (trigger_event_id IS NOT NULL))))
);

-- next
CREATE SEQUENCE core_player_diary_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_player_diary_id_seq OWNED BY core_player_diary.id;

-- next
CREATE TABLE core_player_diary_receipt (
    id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    scope_key text NOT NULL,
    trigger_kind text NOT NULL,
    trigger_event_id bigint,
    request_id text,
    outcome text NOT NULL,
    reason text,
    entry_id bigint,
    created_at timestamp(6) with time zone NOT NULL,
    finished_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    CONSTRAINT core_player_diary_receipt_outcome CHECK ((outcome = ANY (ARRAY['running'::text, 'written'::text, 'existing'::text, 'skipped'::text, 'failed'::text, 'revoked'::text]))),
    CONSTRAINT core_player_diary_receipt_reason CHECK (((reason IS NULL) OR (reason ~ '^[a-z_]{1,40}$'::text))),
    CONSTRAINT core_player_diary_receipt_trigger CHECK ((((trigger_kind = 'manual'::text) AND (trigger_event_id IS NULL) AND (request_id IS NULL)) OR ((trigger_kind = ANY (ARRAY['sleep'::text, 'wait'::text])) AND (trigger_event_id IS NOT NULL) AND (request_id IS NOT NULL))))
);

-- next
CREATE SEQUENCE core_player_diary_receipt_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_player_diary_receipt_id_seq OWNED BY core_player_diary_receipt.id;

-- next
CREATE TABLE core_player_diary_setting (
    playthrough_id uuid NOT NULL,
    enabled boolean DEFAULT false NOT NULL,
    after_sleep boolean DEFAULT false NOT NULL,
    after_wait boolean DEFAULT false NOT NULL,
    standing_consent character(64) DEFAULT NULL::bpchar,
    consent_granted_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    revision bigint DEFAULT 0 NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    CONSTRAINT core_player_diary_setting_consent CHECK ((((standing_consent IS NULL) AND (consent_granted_at IS NULL)) OR ((standing_consent ~ '^[0-9a-f]{64}$'::text) AND (consent_granted_at IS NOT NULL)))),
    CONSTRAINT core_player_diary_setting_revision CHECK ((revision >= 0))
);

-- next
CREATE TABLE core_playthrough (
    playthrough_id uuid NOT NULL,
    active boolean DEFAULT false NOT NULL,
    last_saved_gamets bigint,
    last_loaded_gamets bigint,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    player_background text DEFAULT ''::text NOT NULL,
    background_revision bigint DEFAULT 0 NOT NULL,
    background_updated_at timestamp(0) without time zone DEFAULT NULL::timestamp without time zone,
    companion_comment_session uuid,
    player_speech_style text DEFAULT ''::text NOT NULL,
    player_bio_known_by_all boolean DEFAULT false NOT NULL,
    player_appearance text DEFAULT ''::text NOT NULL,
    character_name text DEFAULT ''::text NOT NULL,
    character_race text DEFAULT ''::text NOT NULL,
    character_level integer,
    last_location text DEFAULT ''::text NOT NULL,
    last_save_file text DEFAULT ''::text NOT NULL,
    last_played_at timestamp(0) with time zone DEFAULT NULL::timestamp with time zone,
    save_name text,
    narrator_preferences jsonb DEFAULT '{}'::jsonb NOT NULL,
    character_voice_type text DEFAULT ''::text NOT NULL,
    player_portrait_image_id character varying(36),
    player_portrait_override_id character varying(36),
    player_portrait_signature character varying(256) DEFAULT ''::character varying NOT NULL,
    player_portrait_refresh boolean DEFAULT false NOT NULL,
    CONSTRAINT core_playthrough_appearance_length CHECK ((char_length(player_appearance) <= 1400)),
    CONSTRAINT core_playthrough_background_length CHECK ((char_length(player_background) <= 4000)),
    CONSTRAINT core_playthrough_background_revision CHECK ((background_revision >= 0)),
    CONSTRAINT core_playthrough_save_name_length CHECK (((save_name IS NULL) OR ((char_length(save_name) >= 1) AND (char_length(save_name) <= 80)))),
    CONSTRAINT core_playthrough_speech_style_length CHECK ((char_length(player_speech_style) <= 1400))
);

-- next
CREATE TABLE core_playthrough_copy (
    copy_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    label text NOT NULL,
    payload jsonb NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_playthrough_copy_label CHECK (((char_length(label) >= 1) AND (char_length(label) <= 128))),
    CONSTRAINT core_playthrough_copy_payload CHECK ((((jsonb_typeof(payload) = 'object'::text) AND ((payload ->> 'playthrough_id'::text) = (playthrough_id)::text) AND (jsonb_typeof((payload -> 'runtime'::text)) = 'array'::text) AND (jsonb_typeof((payload -> 'history'::text)) = 'array'::text) AND (jsonb_typeof((payload -> 'save_points'::text)) = 'array'::text) AND (((payload ->> 'version'::text) = '1'::text) OR (((payload ->> 'version'::text) = '2'::text) AND (jsonb_typeof((payload -> 'tables'::text)) = 'object'::text) AND (jsonb_typeof((payload -> 'player'::text)) = 'object'::text)))) IS TRUE))
);

-- next
CREATE TABLE core_playthrough_copy_cleanup_preview (
    preview_token uuid NOT NULL,
    copy_ids jsonb NOT NULL,
    expires_at timestamp(6) with time zone NOT NULL,
    consumed_at timestamp(6) with time zone,
    outcome jsonb,
    CONSTRAINT core_playthrough_copy_cleanup_preview_ids CHECK (((jsonb_typeof(copy_ids) = 'array'::text) AND ((jsonb_array_length(copy_ids) >= 1) AND (jsonb_array_length(copy_ids) <= 50)))),
    CONSTRAINT core_playthrough_copy_cleanup_preview_outcome CHECK (((consumed_at IS NULL) = (outcome IS NULL)))
);

-- next
CREATE TABLE core_playthrough_copy_recovery (
    copy_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    label text NOT NULL,
    payload jsonb NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    deleted_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_playthrough_copy_recovery_label CHECK (((char_length(label) >= 1) AND (char_length(label) <= 128))),
    CONSTRAINT core_playthrough_copy_recovery_payload CHECK ((((jsonb_typeof(payload) = 'object'::text) AND ((payload ->> 'playthrough_id'::text) = (playthrough_id)::text) AND (jsonb_typeof((payload -> 'runtime'::text)) = 'array'::text) AND (jsonb_typeof((payload -> 'history'::text)) = 'array'::text) AND (jsonb_typeof((payload -> 'save_points'::text)) = 'array'::text) AND (((payload ->> 'version'::text) = '1'::text) OR (((payload ->> 'version'::text) = '2'::text) AND (jsonb_typeof((payload -> 'tables'::text)) = 'object'::text) AND (jsonb_typeof((payload -> 'player'::text)) = 'object'::text)))) IS TRUE))
);

-- next
CREATE TABLE core_plugin_actor_fact (
    playthrough_id uuid NOT NULL,
    rid text NOT NULL,
    state_key text NOT NULL,
    text text NOT NULL,
    updated_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_plugin_actor_state (
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    rid text NOT NULL,
    state_key text NOT NULL,
    text text NOT NULL,
    expires_at timestamp(6) with time zone NOT NULL,
    updated_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_plugin_change (
    plugin_id text NOT NULL,
    kind text NOT NULL,
    target text NOT NULL,
    value jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    updated_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_plugin_change_kind_check CHECK ((kind = ANY (ARRAY['profile'::text, 'config'::text, 'npc'::text, 'setting_override'::text, 'npc_profile'::text, 'prompt'::text, 'action'::text])))
);

-- next
CREATE TABLE core_plugin_event_mark (
    plugin_id text NOT NULL,
    event_id bigint NOT NULL,
    hidden boolean DEFAULT false NOT NULL,
    note text,
    updated_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_plugin_event_mark_note_check CHECK (((note IS NULL) OR ((char_length(note) >= 1) AND (char_length(note) <= 300))))
);

-- next
CREATE TABLE core_plugin_event_tag (
    plugin_id text NOT NULL,
    event_id bigint NOT NULL,
    tag text NOT NULL,
    created_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_plugin_event_tag_tag_check CHECK (((char_length(tag) >= 1) AND (char_length(tag) <= 100)))
);

-- next
CREATE TABLE core_plugin_events (
    id bigint NOT NULL,
    plugin_id text NOT NULL,
    hook text NOT NULL,
    payload jsonb DEFAULT '{}'::jsonb NOT NULL,
    attempts integer DEFAULT 0 NOT NULL,
    last_error text,
    available_at timestamp(6) with time zone NOT NULL,
    failed_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    created_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE SEQUENCE core_plugin_events_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_plugin_events_id_seq OWNED BY core_plugin_events.id;

-- next
CREATE TABLE core_plugin_migrations (
    plugin_id text NOT NULL,
    name text NOT NULL,
    applied_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_plugin_override (
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    scope_id text NOT NULL,
    character_id integer NOT NULL,
    override_key text NOT NULL,
    value text NOT NULL,
    source text NOT NULL,
    plugin_id text,
    created_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_plugin_override_override_key_check CHECK ((override_key = ANY (ARRAY['mute'::text, 'busy'::text, 'listen_distance'::text, 'comment_cooldown'::text]))),
    CONSTRAINT core_plugin_override_source_check CHECK ((source = ANY (ARRAY['server'::text, 'game'::text])))
);

-- next
CREATE TABLE core_plugin_request (
    request_id uuid NOT NULL,
    plugin_id text NOT NULL,
    kind text NOT NULL,
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    character_id integer,
    action text,
    params jsonb DEFAULT '{}'::jsonb NOT NULL,
    status text NOT NULL,
    detail text,
    created_at timestamp(6) with time zone NOT NULL,
    due_at timestamp(6) with time zone NOT NULL,
    completed_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    CONSTRAINT core_plugin_request_kind_check CHECK ((kind = ANY (ARRAY['notify'::text, 'turn'::text, 'action'::text, 'mod_event'::text, 'override'::text, 'say'::text, 'interrupt'::text, 'letter'::text, 'director'::text, 'core_event'::text]))),
    CONSTRAINT core_plugin_request_status_check CHECK ((status = ANY (ARRAY['scheduled'::text, 'sent'::text, 'dropped'::text, 'used'::text, 'succeeded'::text, 'failed'::text, 'skipped'::text, 'unknown'::text, 'expired'::text])))
);

-- next
CREATE TABLE core_plugin_save_store (
    plugin_id text NOT NULL,
    playthrough_id uuid NOT NULL,
    store_key text NOT NULL,
    gamets bigint NOT NULL,
    value jsonb,
    updated_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_plugin_store (
    plugin_id text NOT NULL,
    store_key text NOT NULL,
    value jsonb DEFAULT 'null'::jsonb NOT NULL,
    updated_at timestamp(6) with time zone NOT NULL
);

-- next
CREATE TABLE core_plugins (
    id text NOT NULL,
    name text NOT NULL,
    version text NOT NULL,
    state text NOT NULL,
    settings jsonb DEFAULT '{}'::jsonb NOT NULL,
    failure_count integer DEFAULT 0 NOT NULL,
    failures_since timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    last_error text,
    last_error_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    installed_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    source text DEFAULT 'manual'::text NOT NULL,
    folder_hash text,
    store_path text,
    user_disabled boolean DEFAULT false NOT NULL,
    state_reason text,
    last_seen_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone
);

-- next
CREATE TABLE core_profile_chat_mode (
    profile_id integer NOT NULL,
    mode_key text NOT NULL,
    connector_id integer NOT NULL
);

-- next
CREATE TABLE core_profile_settings_preset (
    id integer NOT NULL,
    name character varying(60) NOT NULL,
    name_key character varying(180) NOT NULL,
    revision integer NOT NULL,
    snapshot jsonb NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_profile_settings_preset_name CHECK ((btrim((name)::text) <> ''::text)),
    CONSTRAINT core_profile_settings_preset_revision CHECK ((revision > 0)),
    CONSTRAINT core_profile_settings_preset_snapshot CHECK ((jsonb_typeof(snapshot) = 'object'::text))
);

-- next
CREATE SEQUENCE core_profile_settings_preset_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_profile_settings_preset_id_seq OWNED BY core_profile_settings_preset.id;

-- next
CREATE TABLE core_profiles (
    id integer NOT NULL,
    label text,
    tts_connector_id integer,
    itt_connector_id integer,
    llm_primary_id integer,
    llm_secondary_id integer,
    llm_tertiary_id integer,
    llm_quaternary_id integer,
    llm_formatter_id integer,
    llm_fallback_id integer,
    metadata jsonb,
    diary_connector_id integer,
    slot integer,
    prompt text,
    settings_role text,
    CONSTRAINT core_profiles_settings_role_check CHECK (((settings_role IS NULL) OR (settings_role = 'npc_defaults'::text))),
    CONSTRAINT core_profiles_settings_role_hollow CHECK (((settings_role IS NULL) OR ((tts_connector_id IS NULL) AND (itt_connector_id IS NULL) AND (llm_primary_id IS NULL) AND (llm_secondary_id IS NULL) AND (llm_tertiary_id IS NULL) AND (llm_quaternary_id IS NULL) AND (llm_formatter_id IS NULL) AND (llm_fallback_id IS NULL) AND (diary_connector_id IS NULL))))
);

-- next
CREATE SEQUENCE core_profiles_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_profiles_id_seq OWNED BY core_profiles.id;

-- next
CREATE TABLE core_prompt_template_override (
    template_id text NOT NULL,
    addition text,
    previous_addition text,
    revision bigint NOT NULL,
    contract_version integer NOT NULL,
    shipped_digest text NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    wording_mode text DEFAULT 'append'::text NOT NULL,
    previous_wording_mode text,
    CONSTRAINT core_prompt_template_override_contract_version_check CHECK ((contract_version > 0)),
    CONSTRAINT core_prompt_template_override_id_check CHECK ((template_id ~ '^[a-z][a-z0-9_]{0,79}$'::text)),
    CONSTRAINT core_prompt_template_override_previous_length_check CHECK (((previous_addition IS NULL) OR ((char_length(previous_addition) >= 1) AND (char_length(previous_addition) <= 4000)))),
    CONSTRAINT core_prompt_template_override_previous_wording_mode_check CHECK ((previous_wording_mode = ANY (ARRAY['append'::text, 'replace'::text]))),
    CONSTRAINT core_prompt_template_override_revision_check CHECK ((revision > 0)),
    CONSTRAINT core_prompt_template_override_shipped_digest_check CHECK ((shipped_digest ~ '^[0-9a-f]{64}$'::text)),
    CONSTRAINT core_prompt_template_override_wording_length_check CHECK (((addition IS NULL) OR ((char_length(addition) >= 1) AND (char_length(addition) <= 4000)))),
    CONSTRAINT core_prompt_template_override_wording_mode_check CHECK ((wording_mode = ANY (ARRAY['append'::text, 'replace'::text])))
);

-- next
CREATE TABLE core_reply_rating (
    log_id bigint NOT NULL,
    rating smallint NOT NULL,
    tags jsonb DEFAULT '[]'::jsonb NOT NULL,
    note text DEFAULT ''::text NOT NULL,
    expected_reply text DEFAULT ''::text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_reply_rating_range CHECK (((rating >= 1) AND (rating <= 5)))
);

-- next
CREATE TABLE core_save_point (
    playthrough_id uuid NOT NULL,
    gamets bigint NOT NULL,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_scene_note (
    playthrough_id uuid NOT NULL,
    text text NOT NULL,
    updated_at timestamp(6) with time zone NOT NULL,
    CONSTRAINT core_scene_note_text CHECK (((octet_length(text) >= 1) AND (octet_length(text) <= 500)))
);

-- next
CREATE TABLE core_server (
    id integer NOT NULL,
    version character varying(255) NOT NULL,
    release_name character varying(255) NOT NULL,
    release_date date,
    status text,
    status_checked_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    schema_version text,
    status_report jsonb DEFAULT '{}'::jsonb NOT NULL
);

-- next
CREATE TABLE core_skyrim_stat_snapshot (
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    captured_at timestamp(6) with time zone NOT NULL,
    counters jsonb NOT NULL,
    CONSTRAINT core_skyrim_stat_snapshot_counters_check CHECK ((jsonb_typeof(counters) = 'object'::text))
);

-- next
CREATE TABLE core_soulgaze_image (
    image_id character varying(36) NOT NULL,
    source character varying(16) NOT NULL,
    playthrough_id character varying(36) DEFAULT ''::character varying NOT NULL,
    subject_kind character varying(16),
    subject_id bigint,
    subject_name text,
    location_name text,
    gamets bigint,
    mime character varying(32) NOT NULL,
    bytes integer NOT NULL,
    width integer,
    height integer,
    sha256 character(64) NOT NULL,
    description text,
    prompt text,
    parent_image_id character varying(36),
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_soulgaze_image_mime_check CHECK (((mime)::text = ANY ((ARRAY['image/jpeg'::character varying, 'image/png'::character varying, 'image/webp'::character varying, 'video/mp4'::character varying])::text[]))),
    CONSTRAINT core_soulgaze_image_source_check CHECK (((source)::text = ANY ((ARRAY['scene'::character varying, 'capture'::character varying, 'portrait'::character varying, 'action'::character varying, 'upload'::character varying, 'reimagine'::character varying, 'animate'::character varying, 'perception'::character varying, 'player'::character varying])::text[]))),
    CONSTRAINT core_soulgaze_image_subject_kind_check CHECK (((subject_kind IS NULL) OR ((subject_kind)::text = ANY ((ARRAY['npc'::character varying, 'location'::character varying])::text[]))))
);

-- next
CREATE TABLE core_stt_connector (
    id integer NOT NULL,
    driver text,
    label text,
    metadata jsonb,
    api_badge_id integer,
    url text
);

-- next
CREATE SEQUENCE core_stt_connector_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_stt_connector_id_seq OWNED BY core_stt_connector.id;

-- next
CREATE TABLE core_timeline_branch (
    branch_id uuid NOT NULL,
    playthrough_id uuid NOT NULL,
    from_gamets bigint NOT NULL,
    to_gamets bigint NOT NULL,
    cause text NOT NULL,
    session_id uuid,
    status text DEFAULT 'pending'::text NOT NULL,
    summary jsonb DEFAULT '{}'::jsonb NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    decided_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    CONSTRAINT core_timeline_branch_cause CHECK ((cause = ANY (ARRAY['load'::text, 'save'::text, 'edit'::text]))),
    CONSTRAINT core_timeline_branch_span CHECK (((to_gamets > from_gamets) OR ((cause = 'edit'::text) AND (to_gamets >= from_gamets)))),
    CONSTRAINT core_timeline_branch_status CHECK ((status = ANY (ARRAY['pending'::text, 'kept'::text, 'discarded'::text, 'restored'::text])))
);

-- next
CREATE TABLE core_timeline_branch_row (
    row_id bigint NOT NULL,
    branch_id uuid NOT NULL,
    table_name text NOT NULL,
    row_data jsonb NOT NULL
);

-- next
ALTER TABLE core_timeline_branch_row ALTER COLUMN row_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME core_timeline_branch_row_row_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_timeline_control (
    control_id smallint NOT NULL,
    control_revision bigint DEFAULT 0 NOT NULL,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_timeline_control_single_row CHECK ((control_id = 1))
);

-- next
CREATE TABLE core_tts_connector (
    id integer NOT NULL,
    driver text,
    label text,
    metadata jsonb,
    api_badge_id integer,
    url text,
    voice_field text
);

-- next
CREATE SEQUENCE core_tts_connector_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_tts_connector_id_seq OWNED BY core_tts_connector.id;

-- next
CREATE TABLE core_tts_filler (
    id integer NOT NULL,
    line text NOT NULL,
    shipped boolean DEFAULT false NOT NULL,
    enabled boolean DEFAULT true NOT NULL,
    revision integer DEFAULT 1 NOT NULL,
    CONSTRAINT core_tts_filler_line_check CHECK ((((octet_length(line) >= 1) AND (octet_length(line) <= 64)) AND (line = btrim(line))))
);

-- next
ALTER TABLE core_tts_filler ALTER COLUMN id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME core_tts_filler_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

-- next
CREATE TABLE core_use_soulgaze_claim (
    message_id bigint NOT NULL,
    claimed_at timestamp(6) with time zone DEFAULT now() NOT NULL,
    description_sha256 character varying(64),
    CONSTRAINT core_use_soulgaze_claim_message CHECK ((message_id >= 1))
);

-- next
CREATE TABLE core_vanilla_quest_decision (
    decision_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    message_id bigint NOT NULL,
    request_id text NOT NULL,
    mode text NOT NULL,
    outcome text NOT NULL,
    reason text,
    options_count integer NOT NULL,
    chosen_info text,
    chosen_quest text,
    probability double precision,
    result jsonb NOT NULL,
    decided_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    ran_at timestamp(6) with time zone,
    CONSTRAINT core_vanilla_quest_decision_mode CHECK ((mode = ANY (ARRAY['shadow'::text, 'live'::text]))),
    CONSTRAINT core_vanilla_quest_decision_options CHECK (((options_count >= 1) AND (options_count <= 32))),
    CONSTRAINT core_vanilla_quest_decision_probability CHECK (((probability IS NULL) OR ((probability >= (0)::double precision) AND (probability <= (1)::double precision)))),
    CONSTRAINT core_vanilla_quest_decision_result CHECK ((jsonb_typeof(result) = 'object'::text))
);

-- next
CREATE SEQUENCE core_vanilla_quest_decision_decision_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_vanilla_quest_decision_decision_id_seq OWNED BY core_vanilla_quest_decision.decision_id;

-- next
CREATE TABLE core_vanilla_quest_rule (
    rule_id integer NOT NULL,
    rule_kind text NOT NULL,
    quest_plugin text,
    quest_editor_id text,
    quest_type text,
    target_plugin text,
    target_editor_id text,
    note text NOT NULL,
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT core_vanilla_quest_rule_shape CHECK ((((rule_kind = 'block_quest'::text) AND (quest_plugin IS NOT NULL) AND (quest_editor_id IS NOT NULL) AND (quest_type IS NULL) AND (target_plugin IS NULL) AND (target_editor_id IS NULL)) OR ((rule_kind = 'block_quest_type'::text) AND (quest_type IS NOT NULL) AND (quest_plugin IS NULL) AND (quest_editor_id IS NULL) AND (target_plugin IS NULL) AND (target_editor_id IS NULL)) OR ((rule_kind = 'allow_cross_quest'::text) AND (quest_plugin IS NOT NULL) AND (quest_editor_id IS NOT NULL) AND (quest_type IS NULL) AND (target_plugin IS NOT NULL)) OR ((rule_kind = 'allow_quest'::text) AND (quest_plugin IS NOT NULL) AND (quest_editor_id IS NOT NULL) AND (quest_type IS NULL) AND (target_plugin IS NULL) AND (target_editor_id IS NULL)) OR ((rule_kind = 'allow_plugin'::text) AND (quest_plugin IS NOT NULL) AND (quest_editor_id IS NULL) AND (quest_type IS NULL) AND (target_plugin IS NULL) AND (target_editor_id IS NULL)) OR ((rule_kind = 'allow_quest_type'::text) AND (quest_type IS NOT NULL) AND (quest_plugin IS NULL) AND (quest_editor_id IS NULL) AND (target_plugin IS NULL) AND (target_editor_id IS NULL))))
);

-- next
CREATE SEQUENCE core_vanilla_quest_rule_rule_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_vanilla_quest_rule_rule_id_seq OWNED BY core_vanilla_quest_rule.rule_id;

-- next
CREATE TABLE core_vision_description (
    subject_kind character varying(16) NOT NULL,
    subject_id bigint NOT NULL,
    playthrough_id character varying(36) DEFAULT ''::character varying NOT NULL,
    description text,
    authored text,
    locked boolean DEFAULT false NOT NULL,
    gamets bigint,
    described_at timestamp(6) with time zone,
    attempted_at timestamp(6) with time zone,
    session_id character varying(64),
    created_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    look_session_id character varying(64),
    equipment_tm bigint,
    frame_tm bigint,
    CONSTRAINT core_vision_description_subject_kind_check CHECK (((subject_kind)::text = ANY ((ARRAY['npc'::character varying, 'location'::character varying])::text[])))
);

-- next
CREATE TABLE core_wait_diary_job (
    wait_event_id bigint NOT NULL,
    playthrough_id uuid NOT NULL,
    queued_at timestamp(6) with time zone NOT NULL,
    finished_at timestamp(6) with time zone DEFAULT NULL::timestamp with time zone,
    outcome jsonb,
    CONSTRAINT core_wait_diary_job_done CHECK (((finished_at IS NULL) = (outcome IS NULL)))
);

-- next
CREATE TABLE core_worker_unit (
    worker text NOT NULL,
    unit_key text NOT NULL,
    failures integer DEFAULT 0 NOT NULL,
    last_error text,
    retry_after timestamp(6) with time zone NOT NULL,
    updated_at timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

-- next
CREATE TABLE core_worldspace (
    worldspace_id bigint NOT NULL,
    plugin character varying(255) NOT NULL,
    baseid character varying(8) NOT NULL,
    editor_id text,
    name text,
    parent_plugin character varying(255) DEFAULT NULL::character varying,
    parent_baseid character varying(8) DEFAULT NULL::character varying,
    uses_parent_map boolean DEFAULT false NOT NULL,
    map_worldspace_id bigint,
    created_at timestamp(6) with time zone NOT NULL,
    updated_at timestamp(6) with time zone NOT NULL,
    lod jsonb,
    CONSTRAINT core_worldspace_baseid_check CHECK (((baseid IS NULL) OR ((baseid)::text ~ '^00[0-9A-F]{6}$'::text))),
    CONSTRAINT core_worldspace_parent_baseid_check CHECK (((parent_baseid IS NULL) OR ((parent_baseid)::text ~ '^00[0-9A-F]{6}$'::text))),
    CONSTRAINT core_worldspace_parent_plugin_check CHECK (((parent_plugin IS NULL) OR (((parent_plugin)::text <> ''::text) AND ((parent_plugin)::text = lower(btrim((parent_plugin)::text)))))),
    CONSTRAINT core_worldspace_plugin_check CHECK (((plugin IS NULL) OR (((plugin)::text <> ''::text) AND ((plugin)::text = lower(btrim((plugin)::text))))))
);

-- next
CREATE SEQUENCE core_worldspace_worldspace_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE core_worldspace_worldspace_id_seq OWNED BY core_worldspace.worldspace_id;

-- next
CREATE TABLE mcp_access_policy (
    policy_id smallint NOT NULL,
    access_mode text NOT NULL,
    CONSTRAINT mcp_access_policy_access_mode_check CHECK ((access_mode = ANY (ARRAY['off'::text, 'read-only'::text, 'read-write'::text]))),
    CONSTRAINT mcp_access_policy_policy_id_check CHECK ((policy_id = 1))
);

-- next
CREATE SEQUENCE server_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

-- next
ALTER SEQUENCE server_id_seq OWNED BY core_server.id;

-- next
CREATE TABLE tmp_sentiment_decision_cache (
    cache_key character(64) NOT NULL,
    model text NOT NULL,
    response jsonb NOT NULL,
    hits integer DEFAULT 0 NOT NULL,
    created_at timestamp with time zone DEFAULT now() NOT NULL,
    last_hit_at timestamp with time zone,
    CONSTRAINT tmp_sentiment_decision_cache_hits_check CHECK ((hits >= 0)),
    CONSTRAINT tmp_sentiment_decision_cache_key_check CHECK ((cache_key ~ '^[0-9a-f]{64}$'::text))
);

-- next
COMMENT ON TABLE tmp_sentiment_decision_cache IS 'Decision model replies of the sentiments worker, keyed by the SHA-256 of model, state and questions, so a replay makes no request. Not a core_ table; SentimentDecisionCacheDAO owns it.';

-- next
ALTER TABLE ONLY core_action_offer_capture ALTER COLUMN id SET DEFAULT nextval('core_action_offer_capture_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_api_badge ALTER COLUMN id SET DEFAULT nextval('core_api_badge_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_assistant_audit ALTER COLUMN id SET DEFAULT nextval('core_assistant_audit_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_assistant_message ALTER COLUMN id SET DEFAULT nextval('core_assistant_message_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bard_song ALTER COLUMN id SET DEFAULT nextval('core_bard_song_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bgl_conversation ALTER COLUMN id SET DEFAULT nextval('core_bgl_conversation_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bgl_history ALTER COLUMN id SET DEFAULT nextval('core_bgl_history_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bgl_ledger ALTER COLUMN id SET DEFAULT nextval('core_bgl_ledger_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bgl_letter ALTER COLUMN id SET DEFAULT nextval('core_bgl_letter_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bgl_merchant ALTER COLUMN id SET DEFAULT nextval('core_bgl_merchant_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bgl_position ALTER COLUMN id SET DEFAULT nextval('core_bgl_position_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bgl_run ALTER COLUMN id SET DEFAULT nextval('core_bgl_run_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_bgl_task ALTER COLUMN id SET DEFAULT nextval('core_bgl_task_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_book ALTER COLUMN id SET DEFAULT nextval('core_book_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_chat_mode ALTER COLUMN id SET DEFAULT nextval('core_chat_mode_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_come_closer_issued ALTER COLUMN issue_id SET DEFAULT nextval('core_come_closer_issued_issue_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_context_event ALTER COLUMN id SET DEFAULT nextval('core_context_event_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_dialogue_request ALTER COLUMN id SET DEFAULT nextval('core_dialogue_request_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_director_scene_note ALTER COLUMN id SET DEFAULT nextval('core_director_scene_note_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_director_scene_plan ALTER COLUMN id SET DEFAULT nextval('core_director_scene_plan_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_game_milestone ALTER COLUMN milestone_id SET DEFAULT nextval('core_game_milestone_milestone_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_gesture_variant ALTER COLUMN id SET DEFAULT nextval('core_gesture_variant_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_itt_connector ALTER COLUMN id SET DEFAULT nextval('core_itt_connector_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_llm_connector ALTER COLUMN id SET DEFAULT nextval('core_llm_connector_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_llm_request_log ALTER COLUMN id SET DEFAULT nextval('core_llm_request_log_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_location ALTER COLUMN location_id SET DEFAULT nextval('core_location_location_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_location_marker ALTER COLUMN id SET DEFAULT nextval('core_location_marker_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_media_request_log ALTER COLUMN id SET DEFAULT nextval('core_media_request_log_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_memory ALTER COLUMN id SET DEFAULT nextval('core_memory_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_memory_recall_audit ALTER COLUMN id SET DEFAULT nextval('core_memory_recall_audit_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_message_queue ALTER COLUMN id SET DEFAULT nextval('core_message_queue_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_music_connector ALTER COLUMN id SET DEFAULT nextval('core_music_connector_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_narrator_diary ALTER COLUMN id SET DEFAULT nextval('core_narrator_diary_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_narrator_npc_action ALTER COLUMN id SET DEFAULT nextval('core_narrator_npc_action_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_npc_diary ALTER COLUMN id SET DEFAULT nextval('core_npc_diary_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_npc_dynamic_profile_history ALTER COLUMN copy_id SET DEFAULT nextval('core_npc_dynamic_profile_history_copy_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_npc_greeting ALTER COLUMN greeting_id SET DEFAULT nextval('core_npc_greeting_greeting_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_npc_profile_rule ALTER COLUMN id SET DEFAULT nextval('core_npc_profile_rule_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_npc_sentiment_recalculation ALTER COLUMN id SET DEFAULT nextval('core_npc_sentiment_recalculation_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_npc_sentiment_snapshot ALTER COLUMN id SET DEFAULT nextval('core_npc_sentiment_snapshot_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_npc_task_progress ALTER COLUMN progress_seq SET DEFAULT nextval('core_npc_task_progress_seq'::regclass);

-- next
ALTER TABLE ONLY core_npc_trigger_happening ALTER COLUMN id SET DEFAULT nextval('core_npc_trigger_happening_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_oghma_update ALTER COLUMN update_id SET DEFAULT nextval('core_oghma_update_update_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_physical_observation ALTER COLUMN id SET DEFAULT nextval('core_physical_observation_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_player_diary ALTER COLUMN id SET DEFAULT nextval('core_player_diary_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_player_diary_receipt ALTER COLUMN id SET DEFAULT nextval('core_player_diary_receipt_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_plugin_events ALTER COLUMN id SET DEFAULT nextval('core_plugin_events_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_profile_settings_preset ALTER COLUMN id SET DEFAULT nextval('core_profile_settings_preset_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_profiles ALTER COLUMN id SET DEFAULT nextval('core_profiles_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_server ALTER COLUMN id SET DEFAULT nextval('server_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_stt_connector ALTER COLUMN id SET DEFAULT nextval('core_stt_connector_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_tts_connector ALTER COLUMN id SET DEFAULT nextval('core_tts_connector_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_vanilla_quest_decision ALTER COLUMN decision_id SET DEFAULT nextval('core_vanilla_quest_decision_decision_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_vanilla_quest_rule ALTER COLUMN rule_id SET DEFAULT nextval('core_vanilla_quest_rule_rule_id_seq'::regclass);

-- next
ALTER TABLE ONLY core_worldspace ALTER COLUMN worldspace_id SET DEFAULT nextval('core_worldspace_worldspace_id_seq'::regclass);
