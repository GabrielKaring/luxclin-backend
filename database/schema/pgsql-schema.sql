--
-- PostgreSQL database dump
--

\restrict XwybSVASbsfH45Glhdvc1uSv2q2d5zhdGMgJQLslUXJUeb73P68UBbqIKkAaEBV

-- Dumped from database version 17.7 (Debian 17.7-3.pgdg13+1)
-- Dumped by pg_dump version 18.3 (Ubuntu 18.3-1.pgdg24.04+1)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET transaction_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Name: btree_gist; Type: EXTENSION; Schema: -; Owner: -
--

CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public;


--
-- Name: EXTENSION btree_gist; Type: COMMENT; Schema: -; Owner: -
--

COMMENT ON EXTENSION btree_gist IS 'support for indexing common datatypes in GiST';


SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: activity_log; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.activity_log (
    id bigint NOT NULL,
    log_name character varying(255),
    description text NOT NULL,
    subject_type character varying(255),
    subject_id uuid,
    causer_type character varying(255),
    causer_id uuid,
    properties json,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    event character varying(255),
    batch_uuid uuid
);


--
-- Name: activity_log_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.activity_log_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: activity_log_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.activity_log_id_seq OWNED BY public.activity_log.id;


--
-- Name: appointment_equipment; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.appointment_equipment (
    appointment_id uuid NOT NULL,
    equipment_id uuid NOT NULL,
    starts_at timestamp(0) without time zone NOT NULL,
    ends_at timestamp(0) without time zone NOT NULL,
    occupies_agenda boolean NOT NULL
);


--
-- Name: appointments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.appointments (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    client_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    procedure_id uuid NOT NULL,
    starts_at timestamp(0) without time zone NOT NULL,
    ends_at timestamp(0) without time zone NOT NULL,
    status character varying(255) DEFAULT 'pending'::character varying NOT NULL,
    price numeric(10,2) NOT NULL,
    notes text,
    cancelled_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    room_id uuid,
    cancellation_reason text,
    late_cancellation boolean DEFAULT false NOT NULL,
    review_reason character varying(255),
    CONSTRAINT appointments_status_check CHECK (((status)::text = ANY (ARRAY['pending'::text, 'confirmed'::text, 'in_progress'::text, 'completed'::text, 'cancelled'::text, 'no_show'::text])))
);


--
-- Name: COLUMN appointments.price; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.appointments.price IS 'Snapshot do preço no momento do agendamento';


--
-- Name: billing_checkouts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.billing_checkouts (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    billing_price_id uuid NOT NULL,
    plan character varying(32) NOT NULL,
    "interval" character varying(16) NOT NULL,
    purpose character varying(32) NOT NULL,
    status character varying(16) NOT NULL,
    amount_cents integer NOT NULL,
    gateway_checkout_id character varying(100) NOT NULL,
    gateway_customer_id character varying(100) NOT NULL,
    url character varying(2048) NOT NULL,
    discarded_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    clinic_subscription_id uuid,
    gateway_product_id character varying(100),
    subscription_period_end timestamp(0) without time zone
);


--
-- Name: billing_payments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.billing_payments (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    clinic_subscription_id uuid NOT NULL,
    billing_checkout_id uuid,
    gateway_checkout_id character varying(100) NOT NULL,
    gateway_payment_id character varying(100),
    amount_cents integer NOT NULL,
    method character varying(16),
    receipt_url character varying(2048),
    paid_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    reversal character varying(16),
    reversed_at timestamp(0) without time zone,
    billing_price_id uuid
);


--
-- Name: billing_prices; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.billing_prices (
    id uuid NOT NULL,
    plan character varying(32) NOT NULL,
    "interval" character varying(16) NOT NULL,
    amount_cents integer NOT NULL,
    founder boolean DEFAULT false NOT NULL,
    external_id character varying(100) NOT NULL,
    gateway_product_id character varying(100),
    active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: billing_refused_renewals; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.billing_refused_renewals (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    clinic_subscription_id uuid NOT NULL,
    gateway_checkout_id character varying(100) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: billing_webhook_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.billing_webhook_events (
    id uuid NOT NULL,
    provider character varying(32) NOT NULL,
    event_id character varying(100) NOT NULL,
    type character varying(100) NOT NULL,
    status character varying(16) NOT NULL,
    gateway_checkout_id character varying(100),
    payload jsonb,
    error character varying(500),
    processed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: cache; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cache (
    key character varying(255) NOT NULL,
    value text NOT NULL,
    expiration bigint NOT NULL
);


--
-- Name: cache_locks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cache_locks (
    key character varying(255) NOT NULL,
    owner character varying(255) NOT NULL,
    expiration bigint NOT NULL
);


--
-- Name: client_alerts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.client_alerts (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    client_id uuid NOT NULL,
    type character varying(255) NOT NULL,
    description character varying(255) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone
);


--
-- Name: client_documents; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.client_documents (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    client_id uuid NOT NULL,
    uploaded_by uuid,
    name character varying(255) NOT NULL,
    category character varying(255) NOT NULL,
    disk character varying(255) NOT NULL,
    path character varying(255) NOT NULL,
    mime_type character varying(255) NOT NULL,
    size bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: client_notes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.client_notes (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    client_id uuid NOT NULL,
    author_id uuid,
    content text NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone
);


--
-- Name: clinic_business_hours; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.clinic_business_hours (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    weekday smallint NOT NULL,
    is_open boolean DEFAULT true NOT NULL,
    opening_time time(0) without time zone,
    closing_time time(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: clinic_notice_marks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.clinic_notice_marks (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    notice character varying(40) NOT NULL,
    cycle_key character varying(100) NOT NULL,
    recipients smallint,
    sent_to_admin boolean,
    sent_at timestamp(0) without time zone,
    payload json,
    attempts smallint DEFAULT '0'::smallint NOT NULL,
    last_attempt_at timestamp(0) without time zone,
    abandoned_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: clinic_registration_intents; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.clinic_registration_intents (
    id uuid NOT NULL,
    clinic_name character varying(255) NOT NULL,
    owner_name character varying(255) NOT NULL,
    email character varying(255) NOT NULL,
    token_hash character(64) NOT NULL,
    terms_version character varying(40) NOT NULL,
    terms_accepted_at timestamp(0) without time zone NOT NULL,
    terms_accepted_ip character varying(45) NOT NULL,
    expires_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: clinic_subscriptions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.clinic_subscriptions (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    plan character varying(32) NOT NULL,
    "interval" character varying(16),
    source character varying(16) NOT NULL,
    status character varying(16) NOT NULL,
    billing_price_id uuid,
    amount_cents integer,
    current_period_start timestamp(0) without time zone,
    current_period_end timestamp(0) without time zone,
    scheduled_plan character varying(32),
    scheduled_interval character varying(16),
    scheduled_change_at timestamp(0) without time zone,
    canceled_at timestamp(0) without time zone,
    ended_at timestamp(0) without time zone,
    gateway_subscription_id character varying(100),
    gateway_customer_id character varying(100),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    gateway_plan_change_price_id uuid,
    gateway_plan_change_id character varying(100),
    gateway_anchored_at timestamp(0) without time zone,
    canceled_by_user_id uuid,
    cancellation_reason character varying(32),
    cancellation_comment character varying(1000),
    gateway_cancel_reason character varying(100)
);


--
-- Name: clinical_record_addenda; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.clinical_record_addenda (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    clinical_record_id uuid NOT NULL,
    author_id uuid NOT NULL,
    notes text NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: clinical_record_photos; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.clinical_record_photos (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    clinical_record_id uuid NOT NULL,
    type character varying(255) NOT NULL,
    disk character varying(255) NOT NULL,
    path character varying(255) NOT NULL,
    thumbnail_path character varying(255),
    original_name character varying(255),
    mime_type character varying(255),
    size bigint,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT clinical_record_photos_type_check CHECK (((type)::text = ANY ((ARRAY['before'::character varying, 'after'::character varying])::text[])))
);


--
-- Name: clinical_records; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.clinical_records (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    appointment_id uuid NOT NULL,
    client_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    notes text NOT NULL,
    skin_observations json,
    applied_products json,
    status character varying(255) DEFAULT 'draft'::character varying NOT NULL,
    finalized_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    CONSTRAINT clinical_records_status_check CHECK (((status)::text = ANY ((ARRAY['draft'::character varying, 'finalized'::character varying])::text[])))
);


--
-- Name: clinics; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.clinics (
    id uuid NOT NULL,
    name character varying(255) NOT NULL,
    document character varying(20),
    email character varying(255),
    phone character varying(20),
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    timezone character varying(64) DEFAULT 'America/Sao_Paulo'::character varying NOT NULL,
    opening_time time(0) without time zone DEFAULT '08:00:00'::time without time zone NOT NULL,
    closing_time time(0) without time zone DEFAULT '18:00:00'::time without time zone NOT NULL,
    uses_commission boolean DEFAULT true NOT NULL,
    legal_name character varying(255),
    zip_code character varying(9),
    street character varying(255),
    number character varying(20),
    complement character varying(255),
    district character varying(255),
    city character varying(255),
    state character varying(2),
    onboarding_step character varying(20) DEFAULT 'completed'::character varying NOT NULL,
    onboarding_completed_at timestamp(0) without time zone,
    notify_appointment_reminder boolean DEFAULT true NOT NULL,
    notify_appointment_confirmation boolean DEFAULT true NOT NULL,
    notify_schedule_review boolean DEFAULT true NOT NULL,
    access_status character varying(255) DEFAULT 'active'::character varying NOT NULL,
    trial_ends_at timestamp(0) without time zone,
    trial_deletion_warned_at timestamp(0) without time zone,
    clinic_settings_confirmed_at timestamp(0) without time zone,
    setup_guide_completed_at timestamp(0) without time zone,
    terms_version character varying(40),
    terms_accepted_at timestamp(0) without time zone,
    terms_accepted_ip character varying(45),
    founder_pricing boolean DEFAULT false NOT NULL,
    financial_module_since timestamp(0) without time zone
);


--
-- Name: COLUMN clinics.document; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.clinics.document IS 'CNPJ ou CPF';


--
-- Name: commissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.commissions (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    appointment_id uuid NOT NULL,
    professional_id uuid NOT NULL,
    procedure_id uuid NOT NULL,
    commission_type character varying(255) NOT NULL,
    commission_value numeric(10,2) NOT NULL,
    price numeric(10,2) NOT NULL,
    amount numeric(10,2) NOT NULL,
    period character varying(7) NOT NULL,
    status character varying(255) DEFAULT 'open'::character varying NOT NULL,
    paid_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT commissions_commission_type_check CHECK (((commission_type)::text = ANY (ARRAY[('percentage'::character varying)::text, ('fixed'::character varying)::text]))),
    CONSTRAINT commissions_status_check CHECK (((status)::text = ANY (ARRAY[('open'::character varying)::text, ('paid'::character varying)::text])))
);


--
-- Name: COLUMN commissions.appointment_id; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.commissions.appointment_id IS 'Uma comissão por agendamento';


--
-- Name: COLUMN commissions.commission_type; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.commissions.commission_type IS 'Snapshot do tipo no momento do atendimento';


--
-- Name: COLUMN commissions.commission_value; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.commissions.commission_value IS 'Snapshot do valor/percentual no momento do atendimento';


--
-- Name: COLUMN commissions.price; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.commissions.price IS 'Snapshot do preço do agendamento';


--
-- Name: COLUMN commissions.amount; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.commissions.amount IS 'Valor calculado da comissão';


--
-- Name: COLUMN commissions.period; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.commissions.period IS 'Período no formato YYYY-MM';


--
-- Name: data_subject_requests; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.data_subject_requests (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    client_id uuid NOT NULL,
    type character varying(255) NOT NULL,
    status character varying(255) DEFAULT 'pending'::character varying NOT NULL,
    executed_by uuid,
    executed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT data_subject_requests_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'completed'::character varying])::text[]))),
    CONSTRAINT data_subject_requests_type_check CHECK (((type)::text = ANY ((ARRAY['export'::character varying, 'deletion'::character varying])::text[])))
);


--
-- Name: equipment; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.equipment (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    name character varying(255) NOT NULL,
    model character varying(255),
    serial_number character varying(255),
    is_active boolean DEFAULT true NOT NULL,
    room_id uuid,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone
);


--
-- Name: failed_jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.failed_jobs (
    id bigint NOT NULL,
    uuid character varying(255) NOT NULL,
    connection text NOT NULL,
    queue text NOT NULL,
    payload text NOT NULL,
    exception text NOT NULL,
    failed_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.failed_jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.failed_jobs_id_seq OWNED BY public.failed_jobs.id;


--
-- Name: invitation_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.invitation_tokens (
    id uuid NOT NULL,
    user_id uuid NOT NULL,
    context character varying(40) NOT NULL,
    token_hash character(64) NOT NULL,
    expires_at timestamp(0) without time zone NOT NULL,
    used_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: job_batches; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.job_batches (
    id character varying(255) NOT NULL,
    name character varying(255) NOT NULL,
    total_jobs integer NOT NULL,
    pending_jobs integer NOT NULL,
    failed_jobs integer NOT NULL,
    failed_job_ids text NOT NULL,
    options text,
    cancelled_at integer,
    created_at integer NOT NULL,
    finished_at integer
);


--
-- Name: jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.jobs (
    id bigint NOT NULL,
    queue character varying(255) NOT NULL,
    payload text NOT NULL,
    attempts smallint NOT NULL,
    reserved_at integer,
    available_at integer NOT NULL,
    created_at integer NOT NULL
);


--
-- Name: jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.jobs_id_seq OWNED BY public.jobs.id;


--
-- Name: maintenance_windows; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.maintenance_windows (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    maintainable_type character varying(255) NOT NULL,
    maintainable_id uuid NOT NULL,
    starts_at timestamp(0) without time zone NOT NULL,
    ends_at timestamp(0) without time zone NOT NULL,
    notes text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone
);


--
-- Name: migrations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.migrations (
    id integer NOT NULL,
    migration character varying(255) NOT NULL,
    batch integer NOT NULL
);


--
-- Name: migrations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.migrations_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: migrations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.migrations_id_seq OWNED BY public.migrations.id;


--
-- Name: ml_feature_snapshots; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ml_feature_snapshots (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    client_id uuid NOT NULL,
    feature_date date NOT NULL,
    feature_version character varying(255) NOT NULL,
    history_days integer NOT NULL,
    feature_values jsonb NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: ml_procedure_sequences; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ml_procedure_sequences (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    feature_date date NOT NULL,
    feature_version character varying(255) NOT NULL,
    age_band smallint,
    procedure_id uuid NOT NULL,
    horizon_days smallint NOT NULL,
    cohort_size integer NOT NULL,
    band_size integer NOT NULL,
    next_procedures jsonb NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: model_has_permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.model_has_permissions (
    permission_id bigint NOT NULL,
    model_type character varying(255) NOT NULL,
    model_uuid uuid NOT NULL,
    clinic_id uuid NOT NULL
);


--
-- Name: model_has_roles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.model_has_roles (
    role_id bigint NOT NULL,
    model_type character varying(255) NOT NULL,
    model_uuid uuid NOT NULL,
    clinic_id uuid NOT NULL
);


--
-- Name: oauth_access_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.oauth_access_tokens (
    id character(80) NOT NULL,
    user_id uuid,
    client_id uuid NOT NULL,
    name character varying(255),
    scopes text,
    revoked boolean NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    expires_at timestamp(0) without time zone
);


--
-- Name: oauth_auth_codes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.oauth_auth_codes (
    id character(80) NOT NULL,
    user_id uuid NOT NULL,
    client_id uuid NOT NULL,
    scopes text,
    revoked boolean NOT NULL,
    expires_at timestamp(0) without time zone
);


--
-- Name: oauth_clients; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.oauth_clients (
    id uuid NOT NULL,
    owner_type character varying(255),
    owner_id bigint,
    name character varying(255) NOT NULL,
    secret character varying(255),
    provider character varying(255),
    redirect_uris text NOT NULL,
    grant_types text NOT NULL,
    revoked boolean NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: oauth_device_codes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.oauth_device_codes (
    id character(80) NOT NULL,
    user_id uuid,
    client_id uuid NOT NULL,
    user_code character(8) NOT NULL,
    scopes text NOT NULL,
    revoked boolean NOT NULL,
    user_approved_at timestamp(0) without time zone,
    last_polled_at timestamp(0) without time zone,
    expires_at timestamp(0) without time zone
);


--
-- Name: oauth_refresh_token_rotations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.oauth_refresh_token_rotations (
    refresh_token_id character(80) NOT NULL,
    family_id uuid NOT NULL,
    access_token_id character(80) NOT NULL,
    rotated_at timestamp(0) without time zone NOT NULL
);


--
-- Name: oauth_refresh_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.oauth_refresh_tokens (
    id character(80) NOT NULL,
    access_token_id character(80) NOT NULL,
    revoked boolean NOT NULL,
    expires_at timestamp(0) without time zone
);


--
-- Name: password_reset_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.password_reset_tokens (
    email character varying(255) NOT NULL,
    token character varying(255) NOT NULL,
    created_at timestamp(0) without time zone
);


--
-- Name: pending_file_deletions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.pending_file_deletions (
    id uuid NOT NULL,
    disk character varying(255) NOT NULL,
    path character varying(255) NOT NULL,
    attempts integer DEFAULT 0 NOT NULL,
    last_attempted_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.permissions (
    id bigint NOT NULL,
    name character varying(255) NOT NULL,
    guard_name character varying(255) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: permissions_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.permissions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: permissions_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.permissions_id_seq OWNED BY public.permissions.id;


--
-- Name: portal_registration_intents; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.portal_registration_intents (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    name character varying(255) NOT NULL,
    email character varying(255) NOT NULL,
    cpf character(11) NOT NULL,
    phone character varying(20),
    token_hash character(64) NOT NULL,
    expires_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: procedure_equipment; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.procedure_equipment (
    procedure_id uuid NOT NULL,
    equipment_id uuid NOT NULL
);


--
-- Name: procedure_professional; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.procedure_professional (
    procedure_id uuid NOT NULL,
    user_id uuid NOT NULL
);


--
-- Name: procedures; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.procedures (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    name character varying(255) NOT NULL,
    description text,
    duration_minutes smallint DEFAULT '60'::smallint NOT NULL,
    price numeric(10,2) NOT NULL,
    commission_type character varying(255) DEFAULT 'percentage'::character varying NOT NULL,
    commission_value numeric(10,2) DEFAULT '0'::numeric NOT NULL,
    available_online boolean DEFAULT false NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    room_required boolean DEFAULT false NOT NULL,
    min_age smallint,
    max_age smallint,
    category character varying(255),
    CONSTRAINT procedures_age_range_check CHECK (((max_age IS NULL) OR ((min_age IS NOT NULL) AND (max_age >= min_age)))),
    CONSTRAINT procedures_commission_type_check CHECK (((commission_type)::text = ANY (ARRAY[('percentage'::character varying)::text, ('fixed'::character varying)::text])))
);


--
-- Name: professional_absences; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.professional_absences (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    user_id uuid NOT NULL,
    starts_at timestamp(0) without time zone NOT NULL,
    ends_at timestamp(0) without time zone NOT NULL,
    reason character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: professional_profiles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.professional_profiles (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    user_id uuid NOT NULL,
    job_title character varying(80),
    council_registration character varying(40),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: role_has_permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.role_has_permissions (
    permission_id bigint NOT NULL,
    role_id bigint NOT NULL
);


--
-- Name: roles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.roles (
    id bigint NOT NULL,
    clinic_id uuid,
    name character varying(255) NOT NULL,
    guard_name character varying(255) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: roles_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.roles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: roles_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.roles_id_seq OWNED BY public.roles.id;


--
-- Name: rooms; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.rooms (
    id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    name character varying(255) NOT NULL,
    capacity smallint DEFAULT '1'::smallint NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone
);


--
-- Name: sessions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sessions (
    id character varying(255) NOT NULL,
    user_id uuid,
    ip_address character varying(45),
    user_agent text,
    payload text NOT NULL,
    last_activity integer NOT NULL
);


--
-- Name: trial_fingerprints; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.trial_fingerprints (
    id uuid NOT NULL,
    kind character varying(16) NOT NULL,
    digest character(64) NOT NULL,
    origin_clinic_id uuid NOT NULL,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: undeliverable_addresses; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.undeliverable_addresses (
    id uuid NOT NULL,
    address character varying(255) NOT NULL,
    classification character varying(255) NOT NULL,
    blocked_until timestamp(0) without time zone,
    reported_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT undeliverable_addresses_classification_check CHECK (((classification)::text = ANY ((ARRAY['permanent'::character varying, 'transient'::character varying, 'undetermined'::character varying])::text[])))
);


--
-- Name: users; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.users (
    id uuid NOT NULL,
    clinic_id uuid,
    name character varying(255) NOT NULL,
    email character varying(255),
    email_verified_at timestamp(0) without time zone,
    password character varying(255),
    remember_token character varying(100),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    cpf character varying(14),
    phone character varying(20),
    is_active boolean DEFAULT true NOT NULL,
    birth_date date,
    gender character varying(20),
    notes text,
    guardian_name character varying(255),
    guardian_cpf character varying(14),
    anonymized_at timestamp(0) without time zone,
    login_locked_at timestamp(0) without time zone,
    is_vip boolean DEFAULT false NOT NULL,
    pending_email character varying(255),
    setup_tour_completed_at timestamp(0) without time zone
);


--
-- Name: COLUMN users.cpf; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.users.cpf IS 'CPF do cliente do portal';


--
-- Name: activity_log id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.activity_log ALTER COLUMN id SET DEFAULT nextval('public.activity_log_id_seq'::regclass);


--
-- Name: failed_jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs ALTER COLUMN id SET DEFAULT nextval('public.failed_jobs_id_seq'::regclass);


--
-- Name: jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs ALTER COLUMN id SET DEFAULT nextval('public.jobs_id_seq'::regclass);


--
-- Name: migrations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations ALTER COLUMN id SET DEFAULT nextval('public.migrations_id_seq'::regclass);


--
-- Name: permissions id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.permissions ALTER COLUMN id SET DEFAULT nextval('public.permissions_id_seq'::regclass);


--
-- Name: roles id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles ALTER COLUMN id SET DEFAULT nextval('public.roles_id_seq'::regclass);


--
-- Name: activity_log activity_log_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.activity_log
    ADD CONSTRAINT activity_log_pkey PRIMARY KEY (id);


--
-- Name: appointment_equipment appointment_equipment_no_overlap; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_equipment
    ADD CONSTRAINT appointment_equipment_no_overlap EXCLUDE USING gist (equipment_id WITH =, tsrange(starts_at, ends_at) WITH &&) WHERE (occupies_agenda);


--
-- Name: appointment_equipment appointment_equipment_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_equipment
    ADD CONSTRAINT appointment_equipment_pkey PRIMARY KEY (appointment_id, equipment_id);


--
-- Name: appointments appointments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_pkey PRIMARY KEY (id);


--
-- Name: appointments appointments_professional_no_overlap; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_professional_no_overlap EXCLUDE USING gist (professional_id WITH =, tsrange(starts_at, ends_at) WITH &&) WHERE (((professional_id IS NOT NULL) AND (deleted_at IS NULL) AND ((status)::text <> ALL (ARRAY['cancelled'::text, 'no_show'::text]))));


--
-- Name: appointments appointments_room_no_overlap; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_room_no_overlap EXCLUDE USING gist (room_id WITH =, tsrange(starts_at, ends_at) WITH &&) WHERE (((room_id IS NOT NULL) AND (deleted_at IS NULL) AND ((status)::text <> ALL (ARRAY['cancelled'::text, 'no_show'::text]))));


--
-- Name: billing_checkouts billing_checkouts_gateway_checkout_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_checkouts
    ADD CONSTRAINT billing_checkouts_gateway_checkout_id_unique UNIQUE (gateway_checkout_id);


--
-- Name: billing_checkouts billing_checkouts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_checkouts
    ADD CONSTRAINT billing_checkouts_pkey PRIMARY KEY (id);


--
-- Name: billing_payments billing_payments_gateway_checkout_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_payments
    ADD CONSTRAINT billing_payments_gateway_checkout_id_unique UNIQUE (gateway_checkout_id);


--
-- Name: billing_payments billing_payments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_payments
    ADD CONSTRAINT billing_payments_pkey PRIMARY KEY (id);


--
-- Name: billing_prices billing_prices_external_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_prices
    ADD CONSTRAINT billing_prices_external_id_unique UNIQUE (external_id);


--
-- Name: billing_prices billing_prices_gateway_product_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_prices
    ADD CONSTRAINT billing_prices_gateway_product_id_unique UNIQUE (gateway_product_id);


--
-- Name: billing_prices billing_prices_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_prices
    ADD CONSTRAINT billing_prices_pkey PRIMARY KEY (id);


--
-- Name: billing_refused_renewals billing_refused_renewals_gateway_checkout_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_refused_renewals
    ADD CONSTRAINT billing_refused_renewals_gateway_checkout_id_unique UNIQUE (gateway_checkout_id);


--
-- Name: billing_refused_renewals billing_refused_renewals_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_refused_renewals
    ADD CONSTRAINT billing_refused_renewals_pkey PRIMARY KEY (id);


--
-- Name: billing_webhook_events billing_webhook_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_webhook_events
    ADD CONSTRAINT billing_webhook_events_pkey PRIMARY KEY (id);


--
-- Name: billing_webhook_events billing_webhook_events_provider_event_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_webhook_events
    ADD CONSTRAINT billing_webhook_events_provider_event_id_unique UNIQUE (provider, event_id);


--
-- Name: cache_locks cache_locks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cache_locks
    ADD CONSTRAINT cache_locks_pkey PRIMARY KEY (key);


--
-- Name: cache cache_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cache
    ADD CONSTRAINT cache_pkey PRIMARY KEY (key);


--
-- Name: client_alerts client_alerts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_alerts
    ADD CONSTRAINT client_alerts_pkey PRIMARY KEY (id);


--
-- Name: client_documents client_documents_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_documents
    ADD CONSTRAINT client_documents_pkey PRIMARY KEY (id);


--
-- Name: client_notes client_notes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_notes
    ADD CONSTRAINT client_notes_pkey PRIMARY KEY (id);


--
-- Name: clinic_business_hours clinic_business_hours_clinic_id_weekday_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_business_hours
    ADD CONSTRAINT clinic_business_hours_clinic_id_weekday_unique UNIQUE (clinic_id, weekday);


--
-- Name: clinic_business_hours clinic_business_hours_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_business_hours
    ADD CONSTRAINT clinic_business_hours_pkey PRIMARY KEY (id);


--
-- Name: clinic_notice_marks clinic_notice_marks_clinic_id_notice_cycle_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_notice_marks
    ADD CONSTRAINT clinic_notice_marks_clinic_id_notice_cycle_key_unique UNIQUE (clinic_id, notice, cycle_key);


--
-- Name: clinic_notice_marks clinic_notice_marks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_notice_marks
    ADD CONSTRAINT clinic_notice_marks_pkey PRIMARY KEY (id);


--
-- Name: clinic_registration_intents clinic_registration_intents_email_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_registration_intents
    ADD CONSTRAINT clinic_registration_intents_email_unique UNIQUE (email);


--
-- Name: clinic_registration_intents clinic_registration_intents_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_registration_intents
    ADD CONSTRAINT clinic_registration_intents_pkey PRIMARY KEY (id);


--
-- Name: clinic_registration_intents clinic_registration_intents_token_hash_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_registration_intents
    ADD CONSTRAINT clinic_registration_intents_token_hash_unique UNIQUE (token_hash);


--
-- Name: clinic_subscriptions clinic_subscriptions_gateway_subscription_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_subscriptions
    ADD CONSTRAINT clinic_subscriptions_gateway_subscription_id_unique UNIQUE (gateway_subscription_id);


--
-- Name: clinic_subscriptions clinic_subscriptions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_subscriptions
    ADD CONSTRAINT clinic_subscriptions_pkey PRIMARY KEY (id);


--
-- Name: clinical_record_addenda clinical_record_addenda_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_record_addenda
    ADD CONSTRAINT clinical_record_addenda_pkey PRIMARY KEY (id);


--
-- Name: clinical_record_photos clinical_record_photos_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_record_photos
    ADD CONSTRAINT clinical_record_photos_pkey PRIMARY KEY (id);


--
-- Name: clinical_records clinical_records_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_records
    ADD CONSTRAINT clinical_records_pkey PRIMARY KEY (id);


--
-- Name: clinics clinics_document_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinics
    ADD CONSTRAINT clinics_document_unique UNIQUE (document);


--
-- Name: clinics clinics_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinics
    ADD CONSTRAINT clinics_pkey PRIMARY KEY (id);


--
-- Name: commissions commissions_appointment_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commissions
    ADD CONSTRAINT commissions_appointment_id_unique UNIQUE (appointment_id);


--
-- Name: commissions commissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commissions
    ADD CONSTRAINT commissions_pkey PRIMARY KEY (id);


--
-- Name: data_subject_requests data_subject_requests_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_subject_requests
    ADD CONSTRAINT data_subject_requests_pkey PRIMARY KEY (id);


--
-- Name: equipment equipment_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.equipment
    ADD CONSTRAINT equipment_pkey PRIMARY KEY (id);


--
-- Name: failed_jobs failed_jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_pkey PRIMARY KEY (id);


--
-- Name: failed_jobs failed_jobs_uuid_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_uuid_unique UNIQUE (uuid);


--
-- Name: invitation_tokens invitation_tokens_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invitation_tokens
    ADD CONSTRAINT invitation_tokens_pkey PRIMARY KEY (id);


--
-- Name: invitation_tokens invitation_tokens_token_hash_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invitation_tokens
    ADD CONSTRAINT invitation_tokens_token_hash_unique UNIQUE (token_hash);


--
-- Name: job_batches job_batches_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.job_batches
    ADD CONSTRAINT job_batches_pkey PRIMARY KEY (id);


--
-- Name: jobs jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs
    ADD CONSTRAINT jobs_pkey PRIMARY KEY (id);


--
-- Name: maintenance_windows maintenance_windows_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.maintenance_windows
    ADD CONSTRAINT maintenance_windows_pkey PRIMARY KEY (id);


--
-- Name: migrations migrations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations
    ADD CONSTRAINT migrations_pkey PRIMARY KEY (id);


--
-- Name: ml_feature_snapshots ml_feature_snapshots_clinic_id_client_id_feature_date_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ml_feature_snapshots
    ADD CONSTRAINT ml_feature_snapshots_clinic_id_client_id_feature_date_unique UNIQUE (clinic_id, client_id, feature_date);


--
-- Name: ml_feature_snapshots ml_feature_snapshots_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ml_feature_snapshots
    ADD CONSTRAINT ml_feature_snapshots_pkey PRIMARY KEY (id);


--
-- Name: ml_procedure_sequences ml_procedure_sequences_clinic_id_feature_date_age_band_procedur; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ml_procedure_sequences
    ADD CONSTRAINT ml_procedure_sequences_clinic_id_feature_date_age_band_procedur UNIQUE NULLS NOT DISTINCT (clinic_id, feature_date, age_band, procedure_id);


--
-- Name: ml_procedure_sequences ml_procedure_sequences_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ml_procedure_sequences
    ADD CONSTRAINT ml_procedure_sequences_pkey PRIMARY KEY (id);


--
-- Name: model_has_permissions model_has_permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.model_has_permissions
    ADD CONSTRAINT model_has_permissions_pkey PRIMARY KEY (clinic_id, permission_id, model_uuid, model_type);


--
-- Name: model_has_roles model_has_roles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.model_has_roles
    ADD CONSTRAINT model_has_roles_pkey PRIMARY KEY (clinic_id, role_id, model_uuid, model_type);


--
-- Name: oauth_access_tokens oauth_access_tokens_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.oauth_access_tokens
    ADD CONSTRAINT oauth_access_tokens_pkey PRIMARY KEY (id);


--
-- Name: oauth_auth_codes oauth_auth_codes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.oauth_auth_codes
    ADD CONSTRAINT oauth_auth_codes_pkey PRIMARY KEY (id);


--
-- Name: oauth_clients oauth_clients_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.oauth_clients
    ADD CONSTRAINT oauth_clients_pkey PRIMARY KEY (id);


--
-- Name: oauth_device_codes oauth_device_codes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.oauth_device_codes
    ADD CONSTRAINT oauth_device_codes_pkey PRIMARY KEY (id);


--
-- Name: oauth_device_codes oauth_device_codes_user_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.oauth_device_codes
    ADD CONSTRAINT oauth_device_codes_user_code_unique UNIQUE (user_code);


--
-- Name: oauth_refresh_token_rotations oauth_refresh_token_rotations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.oauth_refresh_token_rotations
    ADD CONSTRAINT oauth_refresh_token_rotations_pkey PRIMARY KEY (refresh_token_id);


--
-- Name: oauth_refresh_tokens oauth_refresh_tokens_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.oauth_refresh_tokens
    ADD CONSTRAINT oauth_refresh_tokens_pkey PRIMARY KEY (id);


--
-- Name: password_reset_tokens password_reset_tokens_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.password_reset_tokens
    ADD CONSTRAINT password_reset_tokens_pkey PRIMARY KEY (email);


--
-- Name: pending_file_deletions pending_file_deletions_disk_path_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pending_file_deletions
    ADD CONSTRAINT pending_file_deletions_disk_path_unique UNIQUE (disk, path);


--
-- Name: pending_file_deletions pending_file_deletions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.pending_file_deletions
    ADD CONSTRAINT pending_file_deletions_pkey PRIMARY KEY (id);


--
-- Name: permissions permissions_name_guard_name_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_name_guard_name_unique UNIQUE (name, guard_name);


--
-- Name: permissions permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_pkey PRIMARY KEY (id);


--
-- Name: portal_registration_intents portal_registration_intents_clinic_id_email_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.portal_registration_intents
    ADD CONSTRAINT portal_registration_intents_clinic_id_email_unique UNIQUE (clinic_id, email);


--
-- Name: portal_registration_intents portal_registration_intents_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.portal_registration_intents
    ADD CONSTRAINT portal_registration_intents_pkey PRIMARY KEY (id);


--
-- Name: portal_registration_intents portal_registration_intents_token_hash_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.portal_registration_intents
    ADD CONSTRAINT portal_registration_intents_token_hash_unique UNIQUE (token_hash);


--
-- Name: procedure_equipment procedure_equipment_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.procedure_equipment
    ADD CONSTRAINT procedure_equipment_pkey PRIMARY KEY (procedure_id, equipment_id);


--
-- Name: procedure_professional procedure_professional_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.procedure_professional
    ADD CONSTRAINT procedure_professional_pkey PRIMARY KEY (procedure_id, user_id);


--
-- Name: procedures procedures_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.procedures
    ADD CONSTRAINT procedures_pkey PRIMARY KEY (id);


--
-- Name: professional_absences professional_absences_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_absences
    ADD CONSTRAINT professional_absences_pkey PRIMARY KEY (id);


--
-- Name: professional_profiles professional_profiles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_profiles
    ADD CONSTRAINT professional_profiles_pkey PRIMARY KEY (id);


--
-- Name: professional_profiles professional_profiles_user_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_profiles
    ADD CONSTRAINT professional_profiles_user_id_unique UNIQUE (user_id);


--
-- Name: role_has_permissions role_has_permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_has_permissions
    ADD CONSTRAINT role_has_permissions_pkey PRIMARY KEY (permission_id, role_id);


--
-- Name: roles roles_clinic_id_name_guard_name_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_clinic_id_name_guard_name_unique UNIQUE (clinic_id, name, guard_name);


--
-- Name: roles roles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_pkey PRIMARY KEY (id);


--
-- Name: rooms rooms_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.rooms
    ADD CONSTRAINT rooms_pkey PRIMARY KEY (id);


--
-- Name: sessions sessions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sessions
    ADD CONSTRAINT sessions_pkey PRIMARY KEY (id);


--
-- Name: trial_fingerprints trial_fingerprints_kind_digest_origin_clinic_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.trial_fingerprints
    ADD CONSTRAINT trial_fingerprints_kind_digest_origin_clinic_id_unique UNIQUE (kind, digest, origin_clinic_id);


--
-- Name: trial_fingerprints trial_fingerprints_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.trial_fingerprints
    ADD CONSTRAINT trial_fingerprints_pkey PRIMARY KEY (id);


--
-- Name: undeliverable_addresses undeliverable_addresses_address_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.undeliverable_addresses
    ADD CONSTRAINT undeliverable_addresses_address_unique UNIQUE (address);


--
-- Name: undeliverable_addresses undeliverable_addresses_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.undeliverable_addresses
    ADD CONSTRAINT undeliverable_addresses_pkey PRIMARY KEY (id);


--
-- Name: users users_clinic_id_cpf_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_clinic_id_cpf_unique UNIQUE (clinic_id, cpf);


--
-- Name: users users_email_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_email_unique UNIQUE (email);


--
-- Name: users users_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_pkey PRIMARY KEY (id);


--
-- Name: activity_log_auth_email_fingerprint_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX activity_log_auth_email_fingerprint_index ON public.activity_log USING btree (((properties ->> 'email_fingerprint'::text))) WHERE ((log_name)::text = 'auth'::text);


--
-- Name: activity_log_log_name_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX activity_log_log_name_index ON public.activity_log USING btree (log_name);


--
-- Name: appointments_client_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_client_id_index ON public.appointments USING btree (client_id);


--
-- Name: appointments_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_clinic_id_index ON public.appointments USING btree (clinic_id);


--
-- Name: appointments_clinic_status_starts_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_clinic_status_starts_at_index ON public.appointments USING btree (clinic_id, status, starts_at);


--
-- Name: appointments_procedure_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_procedure_id_index ON public.appointments USING btree (procedure_id);


--
-- Name: appointments_professional_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_professional_id_index ON public.appointments USING btree (professional_id);


--
-- Name: appointments_room_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX appointments_room_id_index ON public.appointments USING btree (room_id);


--
-- Name: billing_checkouts_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX billing_checkouts_clinic_id_index ON public.billing_checkouts USING btree (clinic_id);


--
-- Name: billing_checkouts_one_pending_per_clinic; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX billing_checkouts_one_pending_per_clinic ON public.billing_checkouts USING btree (clinic_id) WHERE ((status)::text = 'pending'::text);


--
-- Name: billing_payments_clinic_id_paid_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX billing_payments_clinic_id_paid_at_index ON public.billing_payments USING btree (clinic_id, paid_at);


--
-- Name: billing_payments_gateway_payment_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX billing_payments_gateway_payment_id_index ON public.billing_payments USING btree (gateway_payment_id);


--
-- Name: billing_prices_plan_interval_founder_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX billing_prices_plan_interval_founder_active_index ON public.billing_prices USING btree (plan, "interval", founder, active);


--
-- Name: billing_refused_renewals_clinic_subscription_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX billing_refused_renewals_clinic_subscription_id_index ON public.billing_refused_renewals USING btree (clinic_subscription_id);


--
-- Name: billing_webhook_events_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX billing_webhook_events_created_at_index ON public.billing_webhook_events USING btree (created_at);


--
-- Name: billing_webhook_events_gateway_checkout_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX billing_webhook_events_gateway_checkout_id_index ON public.billing_webhook_events USING btree (gateway_checkout_id);


--
-- Name: cache_expiration_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cache_expiration_index ON public.cache USING btree (expiration);


--
-- Name: cache_locks_expiration_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cache_locks_expiration_index ON public.cache_locks USING btree (expiration);


--
-- Name: causer; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX causer ON public.activity_log USING btree (causer_type, causer_id);


--
-- Name: client_alerts_clinic_id_client_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX client_alerts_clinic_id_client_id_index ON public.client_alerts USING btree (clinic_id, client_id);


--
-- Name: client_alerts_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX client_alerts_clinic_id_index ON public.client_alerts USING btree (clinic_id);


--
-- Name: client_documents_clinic_id_client_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX client_documents_clinic_id_client_id_index ON public.client_documents USING btree (clinic_id, client_id);


--
-- Name: client_documents_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX client_documents_clinic_id_index ON public.client_documents USING btree (clinic_id);


--
-- Name: client_notes_clinic_id_client_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX client_notes_clinic_id_client_id_index ON public.client_notes USING btree (clinic_id, client_id);


--
-- Name: client_notes_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX client_notes_clinic_id_index ON public.client_notes USING btree (clinic_id);


--
-- Name: clinic_notice_marks_sent_at_abandoned_at_last_attempt_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinic_notice_marks_sent_at_abandoned_at_last_attempt_at_index ON public.clinic_notice_marks USING btree (sent_at, abandoned_at, last_attempt_at);


--
-- Name: clinic_registration_intents_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinic_registration_intents_expires_at_index ON public.clinic_registration_intents USING btree (expires_at);


--
-- Name: clinic_subscriptions_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinic_subscriptions_clinic_id_index ON public.clinic_subscriptions USING btree (clinic_id);


--
-- Name: clinic_subscriptions_one_active_per_clinic; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX clinic_subscriptions_one_active_per_clinic ON public.clinic_subscriptions USING btree (clinic_id) WHERE ((status)::text = 'active'::text);


--
-- Name: clinical_record_addenda_author_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_record_addenda_author_id_index ON public.clinical_record_addenda USING btree (author_id);


--
-- Name: clinical_record_addenda_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_record_addenda_clinic_id_index ON public.clinical_record_addenda USING btree (clinic_id);


--
-- Name: clinical_record_addenda_clinical_record_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_record_addenda_clinical_record_id_index ON public.clinical_record_addenda USING btree (clinical_record_id);


--
-- Name: clinical_record_photos_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_record_photos_clinic_id_index ON public.clinical_record_photos USING btree (clinic_id);


--
-- Name: clinical_record_photos_clinical_record_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_record_photos_clinical_record_id_index ON public.clinical_record_photos USING btree (clinical_record_id);


--
-- Name: clinical_records_appointment_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_records_appointment_id_index ON public.clinical_records USING btree (appointment_id);


--
-- Name: clinical_records_appointment_id_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX clinical_records_appointment_id_unique ON public.clinical_records USING btree (appointment_id) WHERE (deleted_at IS NULL);


--
-- Name: clinical_records_client_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_records_client_id_index ON public.clinical_records USING btree (client_id);


--
-- Name: clinical_records_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_records_clinic_id_index ON public.clinical_records USING btree (clinic_id);


--
-- Name: clinical_records_professional_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX clinical_records_professional_id_index ON public.clinical_records USING btree (professional_id);


--
-- Name: commissions_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commissions_clinic_id_index ON public.commissions USING btree (clinic_id);


--
-- Name: commissions_period_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commissions_period_index ON public.commissions USING btree (period);


--
-- Name: commissions_procedure_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commissions_procedure_id_index ON public.commissions USING btree (procedure_id);


--
-- Name: commissions_professional_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commissions_professional_id_index ON public.commissions USING btree (professional_id);


--
-- Name: commissions_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX commissions_status_index ON public.commissions USING btree (status);


--
-- Name: data_subject_requests_client_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX data_subject_requests_client_id_index ON public.data_subject_requests USING btree (client_id);


--
-- Name: data_subject_requests_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX data_subject_requests_clinic_id_index ON public.data_subject_requests USING btree (clinic_id);


--
-- Name: data_subject_requests_executed_by_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX data_subject_requests_executed_by_index ON public.data_subject_requests USING btree (executed_by);


--
-- Name: equipment_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX equipment_clinic_id_index ON public.equipment USING btree (clinic_id);


--
-- Name: equipment_clinic_id_name_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX equipment_clinic_id_name_unique ON public.equipment USING btree (clinic_id, name) WHERE (deleted_at IS NULL);


--
-- Name: equipment_room_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX equipment_room_id_index ON public.equipment USING btree (room_id);


--
-- Name: invitation_tokens_user_id_context_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX invitation_tokens_user_id_context_index ON public.invitation_tokens USING btree (user_id, context);


--
-- Name: jobs_queue_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX jobs_queue_index ON public.jobs USING btree (queue);


--
-- Name: maintenance_windows_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX maintenance_windows_clinic_id_index ON public.maintenance_windows USING btree (clinic_id);


--
-- Name: maintenance_windows_clinic_id_starts_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX maintenance_windows_clinic_id_starts_at_index ON public.maintenance_windows USING btree (clinic_id, starts_at);


--
-- Name: maintenance_windows_maintainable_type_maintainable_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX maintenance_windows_maintainable_type_maintainable_id_index ON public.maintenance_windows USING btree (maintainable_type, maintainable_id);


--
-- Name: ml_feature_snapshots_client_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ml_feature_snapshots_client_id_index ON public.ml_feature_snapshots USING btree (client_id);


--
-- Name: ml_feature_snapshots_clinic_id_feature_date_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ml_feature_snapshots_clinic_id_feature_date_index ON public.ml_feature_snapshots USING btree (clinic_id, feature_date);


--
-- Name: model_has_permissions_model_id_model_type_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX model_has_permissions_model_id_model_type_index ON public.model_has_permissions USING btree (model_uuid, model_type);


--
-- Name: model_has_permissions_team_foreign_key_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX model_has_permissions_team_foreign_key_index ON public.model_has_permissions USING btree (clinic_id);


--
-- Name: model_has_roles_model_id_model_type_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX model_has_roles_model_id_model_type_index ON public.model_has_roles USING btree (model_uuid, model_type);


--
-- Name: model_has_roles_team_foreign_key_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX model_has_roles_team_foreign_key_index ON public.model_has_roles USING btree (clinic_id);


--
-- Name: oauth_access_tokens_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_access_tokens_expires_at_index ON public.oauth_access_tokens USING btree (expires_at);


--
-- Name: oauth_access_tokens_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_access_tokens_user_id_index ON public.oauth_access_tokens USING btree (user_id);


--
-- Name: oauth_auth_codes_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_auth_codes_expires_at_index ON public.oauth_auth_codes USING btree (expires_at);


--
-- Name: oauth_auth_codes_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_auth_codes_user_id_index ON public.oauth_auth_codes USING btree (user_id);


--
-- Name: oauth_clients_owner_type_owner_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_clients_owner_type_owner_id_index ON public.oauth_clients USING btree (owner_type, owner_id);


--
-- Name: oauth_device_codes_client_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_device_codes_client_id_index ON public.oauth_device_codes USING btree (client_id);


--
-- Name: oauth_device_codes_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_device_codes_expires_at_index ON public.oauth_device_codes USING btree (expires_at);


--
-- Name: oauth_device_codes_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_device_codes_user_id_index ON public.oauth_device_codes USING btree (user_id);


--
-- Name: oauth_refresh_token_rotations_access_token_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_refresh_token_rotations_access_token_id_index ON public.oauth_refresh_token_rotations USING btree (access_token_id);


--
-- Name: oauth_refresh_token_rotations_family_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_refresh_token_rotations_family_id_index ON public.oauth_refresh_token_rotations USING btree (family_id);


--
-- Name: oauth_refresh_token_rotations_rotated_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_refresh_token_rotations_rotated_at_index ON public.oauth_refresh_token_rotations USING btree (rotated_at);


--
-- Name: oauth_refresh_tokens_access_token_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_refresh_tokens_access_token_id_index ON public.oauth_refresh_tokens USING btree (access_token_id);


--
-- Name: oauth_refresh_tokens_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX oauth_refresh_tokens_expires_at_index ON public.oauth_refresh_tokens USING btree (expires_at);


--
-- Name: pending_file_deletions_attempts_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX pending_file_deletions_attempts_created_at_index ON public.pending_file_deletions USING btree (attempts, created_at);


--
-- Name: portal_registration_intents_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX portal_registration_intents_expires_at_index ON public.portal_registration_intents USING btree (expires_at);


--
-- Name: procedures_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX procedures_clinic_id_index ON public.procedures USING btree (clinic_id);


--
-- Name: professional_absences_clinic_id_user_id_starts_at_ends_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX professional_absences_clinic_id_user_id_starts_at_ends_at_index ON public.professional_absences USING btree (clinic_id, user_id, starts_at, ends_at);


--
-- Name: professional_profiles_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX professional_profiles_clinic_id_index ON public.professional_profiles USING btree (clinic_id);


--
-- Name: roles_team_foreign_key_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX roles_team_foreign_key_index ON public.roles USING btree (clinic_id);


--
-- Name: rooms_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX rooms_clinic_id_index ON public.rooms USING btree (clinic_id);


--
-- Name: rooms_clinic_id_name_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX rooms_clinic_id_name_unique ON public.rooms USING btree (clinic_id, name) WHERE (deleted_at IS NULL);


--
-- Name: sessions_last_activity_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sessions_last_activity_index ON public.sessions USING btree (last_activity);


--
-- Name: sessions_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sessions_user_id_index ON public.sessions USING btree (user_id);


--
-- Name: subject; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX subject ON public.activity_log USING btree (subject_type, subject_id);


--
-- Name: users_clinic_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX users_clinic_id_index ON public.users USING btree (clinic_id);


--
-- Name: appointment_equipment appointment_equipment_appointment_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_equipment
    ADD CONSTRAINT appointment_equipment_appointment_id_foreign FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE CASCADE;


--
-- Name: appointment_equipment appointment_equipment_equipment_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointment_equipment
    ADD CONSTRAINT appointment_equipment_equipment_id_foreign FOREIGN KEY (equipment_id) REFERENCES public.equipment(id);


--
-- Name: appointments appointments_client_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_client_id_foreign FOREIGN KEY (client_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: appointments appointments_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: appointments appointments_procedure_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_procedure_id_foreign FOREIGN KEY (procedure_id) REFERENCES public.procedures(id) ON DELETE CASCADE;


--
-- Name: appointments appointments_professional_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_professional_id_foreign FOREIGN KEY (professional_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: appointments appointments_room_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.appointments
    ADD CONSTRAINT appointments_room_id_foreign FOREIGN KEY (room_id) REFERENCES public.rooms(id) ON DELETE SET NULL;


--
-- Name: billing_checkouts billing_checkouts_billing_price_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_checkouts
    ADD CONSTRAINT billing_checkouts_billing_price_id_foreign FOREIGN KEY (billing_price_id) REFERENCES public.billing_prices(id) ON DELETE RESTRICT;


--
-- Name: billing_checkouts billing_checkouts_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_checkouts
    ADD CONSTRAINT billing_checkouts_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: billing_checkouts billing_checkouts_clinic_subscription_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_checkouts
    ADD CONSTRAINT billing_checkouts_clinic_subscription_id_foreign FOREIGN KEY (clinic_subscription_id) REFERENCES public.clinic_subscriptions(id) ON DELETE RESTRICT;


--
-- Name: billing_payments billing_payments_billing_checkout_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_payments
    ADD CONSTRAINT billing_payments_billing_checkout_id_foreign FOREIGN KEY (billing_checkout_id) REFERENCES public.billing_checkouts(id) ON DELETE RESTRICT;


--
-- Name: billing_payments billing_payments_billing_price_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_payments
    ADD CONSTRAINT billing_payments_billing_price_id_foreign FOREIGN KEY (billing_price_id) REFERENCES public.billing_prices(id) ON DELETE RESTRICT;


--
-- Name: billing_payments billing_payments_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_payments
    ADD CONSTRAINT billing_payments_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE RESTRICT;


--
-- Name: billing_payments billing_payments_clinic_subscription_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_payments
    ADD CONSTRAINT billing_payments_clinic_subscription_id_foreign FOREIGN KEY (clinic_subscription_id) REFERENCES public.clinic_subscriptions(id) ON DELETE RESTRICT;


--
-- Name: billing_refused_renewals billing_refused_renewals_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_refused_renewals
    ADD CONSTRAINT billing_refused_renewals_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE RESTRICT;


--
-- Name: billing_refused_renewals billing_refused_renewals_clinic_subscription_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.billing_refused_renewals
    ADD CONSTRAINT billing_refused_renewals_clinic_subscription_id_foreign FOREIGN KEY (clinic_subscription_id) REFERENCES public.clinic_subscriptions(id) ON DELETE RESTRICT;


--
-- Name: client_alerts client_alerts_client_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_alerts
    ADD CONSTRAINT client_alerts_client_id_foreign FOREIGN KEY (client_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: client_alerts client_alerts_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_alerts
    ADD CONSTRAINT client_alerts_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: client_documents client_documents_client_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_documents
    ADD CONSTRAINT client_documents_client_id_foreign FOREIGN KEY (client_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: client_documents client_documents_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_documents
    ADD CONSTRAINT client_documents_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: client_documents client_documents_uploaded_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_documents
    ADD CONSTRAINT client_documents_uploaded_by_foreign FOREIGN KEY (uploaded_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: client_notes client_notes_author_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_notes
    ADD CONSTRAINT client_notes_author_id_foreign FOREIGN KEY (author_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: client_notes client_notes_client_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_notes
    ADD CONSTRAINT client_notes_client_id_foreign FOREIGN KEY (client_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: client_notes client_notes_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.client_notes
    ADD CONSTRAINT client_notes_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: clinic_business_hours clinic_business_hours_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_business_hours
    ADD CONSTRAINT clinic_business_hours_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: clinic_notice_marks clinic_notice_marks_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_notice_marks
    ADD CONSTRAINT clinic_notice_marks_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: clinic_subscriptions clinic_subscriptions_billing_price_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_subscriptions
    ADD CONSTRAINT clinic_subscriptions_billing_price_id_foreign FOREIGN KEY (billing_price_id) REFERENCES public.billing_prices(id) ON DELETE RESTRICT;


--
-- Name: clinic_subscriptions clinic_subscriptions_canceled_by_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_subscriptions
    ADD CONSTRAINT clinic_subscriptions_canceled_by_user_id_foreign FOREIGN KEY (canceled_by_user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: clinic_subscriptions clinic_subscriptions_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_subscriptions
    ADD CONSTRAINT clinic_subscriptions_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE RESTRICT;


--
-- Name: clinic_subscriptions clinic_subscriptions_gateway_plan_change_price_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinic_subscriptions
    ADD CONSTRAINT clinic_subscriptions_gateway_plan_change_price_id_foreign FOREIGN KEY (gateway_plan_change_price_id) REFERENCES public.billing_prices(id) ON DELETE RESTRICT;


--
-- Name: clinical_record_addenda clinical_record_addenda_author_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_record_addenda
    ADD CONSTRAINT clinical_record_addenda_author_id_foreign FOREIGN KEY (author_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: clinical_record_addenda clinical_record_addenda_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_record_addenda
    ADD CONSTRAINT clinical_record_addenda_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: clinical_record_addenda clinical_record_addenda_clinical_record_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_record_addenda
    ADD CONSTRAINT clinical_record_addenda_clinical_record_id_foreign FOREIGN KEY (clinical_record_id) REFERENCES public.clinical_records(id) ON DELETE CASCADE;


--
-- Name: clinical_record_photos clinical_record_photos_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_record_photos
    ADD CONSTRAINT clinical_record_photos_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: clinical_record_photos clinical_record_photos_clinical_record_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_record_photos
    ADD CONSTRAINT clinical_record_photos_clinical_record_id_foreign FOREIGN KEY (clinical_record_id) REFERENCES public.clinical_records(id) ON DELETE CASCADE;


--
-- Name: clinical_records clinical_records_appointment_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_records
    ADD CONSTRAINT clinical_records_appointment_id_foreign FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE CASCADE;


--
-- Name: clinical_records clinical_records_client_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_records
    ADD CONSTRAINT clinical_records_client_id_foreign FOREIGN KEY (client_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: clinical_records clinical_records_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_records
    ADD CONSTRAINT clinical_records_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: clinical_records clinical_records_professional_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.clinical_records
    ADD CONSTRAINT clinical_records_professional_id_foreign FOREIGN KEY (professional_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: commissions commissions_appointment_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commissions
    ADD CONSTRAINT commissions_appointment_id_foreign FOREIGN KEY (appointment_id) REFERENCES public.appointments(id) ON DELETE CASCADE;


--
-- Name: commissions commissions_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commissions
    ADD CONSTRAINT commissions_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: commissions commissions_procedure_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commissions
    ADD CONSTRAINT commissions_procedure_id_foreign FOREIGN KEY (procedure_id) REFERENCES public.procedures(id) ON DELETE CASCADE;


--
-- Name: commissions commissions_professional_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.commissions
    ADD CONSTRAINT commissions_professional_id_foreign FOREIGN KEY (professional_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: data_subject_requests data_subject_requests_client_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_subject_requests
    ADD CONSTRAINT data_subject_requests_client_id_foreign FOREIGN KEY (client_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: data_subject_requests data_subject_requests_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_subject_requests
    ADD CONSTRAINT data_subject_requests_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: data_subject_requests data_subject_requests_executed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_subject_requests
    ADD CONSTRAINT data_subject_requests_executed_by_foreign FOREIGN KEY (executed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: equipment equipment_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.equipment
    ADD CONSTRAINT equipment_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: equipment equipment_room_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.equipment
    ADD CONSTRAINT equipment_room_id_foreign FOREIGN KEY (room_id) REFERENCES public.rooms(id) ON DELETE SET NULL;


--
-- Name: invitation_tokens invitation_tokens_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.invitation_tokens
    ADD CONSTRAINT invitation_tokens_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: maintenance_windows maintenance_windows_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.maintenance_windows
    ADD CONSTRAINT maintenance_windows_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: ml_feature_snapshots ml_feature_snapshots_client_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ml_feature_snapshots
    ADD CONSTRAINT ml_feature_snapshots_client_id_foreign FOREIGN KEY (client_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: ml_feature_snapshots ml_feature_snapshots_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ml_feature_snapshots
    ADD CONSTRAINT ml_feature_snapshots_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: ml_procedure_sequences ml_procedure_sequences_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ml_procedure_sequences
    ADD CONSTRAINT ml_procedure_sequences_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: ml_procedure_sequences ml_procedure_sequences_procedure_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ml_procedure_sequences
    ADD CONSTRAINT ml_procedure_sequences_procedure_id_foreign FOREIGN KEY (procedure_id) REFERENCES public.procedures(id) ON DELETE CASCADE;


--
-- Name: model_has_permissions model_has_permissions_permission_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.model_has_permissions
    ADD CONSTRAINT model_has_permissions_permission_id_foreign FOREIGN KEY (permission_id) REFERENCES public.permissions(id) ON DELETE CASCADE;


--
-- Name: model_has_roles model_has_roles_role_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.model_has_roles
    ADD CONSTRAINT model_has_roles_role_id_foreign FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;


--
-- Name: portal_registration_intents portal_registration_intents_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.portal_registration_intents
    ADD CONSTRAINT portal_registration_intents_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: procedure_equipment procedure_equipment_equipment_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.procedure_equipment
    ADD CONSTRAINT procedure_equipment_equipment_id_foreign FOREIGN KEY (equipment_id) REFERENCES public.equipment(id) ON DELETE CASCADE;


--
-- Name: procedure_equipment procedure_equipment_procedure_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.procedure_equipment
    ADD CONSTRAINT procedure_equipment_procedure_id_foreign FOREIGN KEY (procedure_id) REFERENCES public.procedures(id) ON DELETE CASCADE;


--
-- Name: procedure_professional procedure_professional_procedure_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.procedure_professional
    ADD CONSTRAINT procedure_professional_procedure_id_foreign FOREIGN KEY (procedure_id) REFERENCES public.procedures(id) ON DELETE CASCADE;


--
-- Name: procedure_professional procedure_professional_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.procedure_professional
    ADD CONSTRAINT procedure_professional_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: procedures procedures_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.procedures
    ADD CONSTRAINT procedures_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: professional_absences professional_absences_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_absences
    ADD CONSTRAINT professional_absences_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: professional_absences professional_absences_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_absences
    ADD CONSTRAINT professional_absences_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: professional_profiles professional_profiles_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_profiles
    ADD CONSTRAINT professional_profiles_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: professional_profiles professional_profiles_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.professional_profiles
    ADD CONSTRAINT professional_profiles_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: role_has_permissions role_has_permissions_permission_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_has_permissions
    ADD CONSTRAINT role_has_permissions_permission_id_foreign FOREIGN KEY (permission_id) REFERENCES public.permissions(id) ON DELETE CASCADE;


--
-- Name: role_has_permissions role_has_permissions_role_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_has_permissions
    ADD CONSTRAINT role_has_permissions_role_id_foreign FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;


--
-- Name: rooms rooms_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.rooms
    ADD CONSTRAINT rooms_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE CASCADE;


--
-- Name: users users_clinic_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_clinic_id_foreign FOREIGN KEY (clinic_id) REFERENCES public.clinics(id) ON DELETE SET NULL;


--
-- PostgreSQL database dump complete
--

\unrestrict XwybSVASbsfH45Glhdvc1uSv2q2d5zhdGMgJQLslUXJUeb73P68UBbqIKkAaEBV

--
-- PostgreSQL database dump
--

\restrict MQuJg8WO4YSXuL8zaNmuZpU1X5PuWigBDaCI8yaA6OeW7jx2gbgLxMW4gqQZ0OH

-- Dumped from database version 17.7 (Debian 17.7-3.pgdg13+1)
-- Dumped by pg_dump version 18.3 (Ubuntu 18.3-1.pgdg24.04+1)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET transaction_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Data for Name: migrations; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.migrations (id, migration, batch) FROM stdin;
1	0001_01_01_000000_create_users_table	1
2	0001_01_01_000001_create_cache_table	1
3	0001_01_01_000002_create_jobs_table	1
4	2026_04_11_163146_create_activity_log_table	1
5	2026_04_11_163147_add_event_column_to_activity_log_table	1
6	2026_04_11_163148_add_batch_uuid_column_to_activity_log_table	1
7	2026_04_11_163224_create_pulse_tables	1
8	2026_04_11_163307_create_permission_tables	1
9	2026_04_11_173414_create_oauth_auth_codes_table	1
10	2026_04_11_173415_create_oauth_access_tokens_table	1
11	2026_04_11_173416_create_oauth_refresh_tokens_table	1
12	2026_04_11_173417_create_oauth_clients_table	1
13	2026_04_11_173418_create_oauth_device_codes_table	1
14	2026_04_11_200000_add_cpf_phone_to_users_table	1
15	2026_04_11_200001_create_procedures_table	1
16	2026_04_11_200002_create_appointments_table	1
17	2026_04_11_200003_create_commissions_table	1
18	2026_05_18_000001_add_is_active_to_users_table	1
19	2026_05_19_000001_fix_oauth_user_id_to_uuid	1
20	2026_05_19_000002_create_rooms_table	1
21	2026_05_19_000003_create_equipment_table	1
22	2026_05_27_000001_add_room_required_to_procedures_and_create_procedure_equipment_table	1
23	2026_06_10_000001_add_patient_fields_to_users_table	2
24	2026_07_01_000001_add_in_progress_status_to_appointments	2
25	2026_07_01_000002_create_clinical_records_table	2
26	2026_07_01_000003_create_clinical_record_photos_table	2
27	2026_07_01_000004_create_clinical_record_addenda_table	2
28	2026_07_01_100001_add_resources_to_appointments_table	2
29	2026_07_01_100002_add_equipment_id_to_procedures_table	2
30	2026_07_17_000001_add_overlap_exclusion_constraints_to_appointments	2
31	2026_07_17_000001_create_data_subject_requests_table	2
32	2026_07_17_000002_add_anonymized_at_to_users_table	2
33	2026_07_23_000001_create_procedure_professional_table	2
34	2026_07_23_000002_add_business_hours_to_clinics_table	2
35	2026_08_02_000001_add_unique_appointment_index_to_clinical_records	2
36	2026_08_04_000001_create_clinic_business_hours_table	2
37	2026_08_05_000001_add_review_reason_to_appointments_table	2
38	2026_08_11_000001_add_uses_commission_to_clinics_table	2
39	2026_08_17_000001_create_oauth_refresh_token_rotations_table	2
40	2026_08_17_000002_create_invitation_tokens_table	2
41	2026_08_17_000003_add_financial_reports_index_to_appointments_table	2
42	2026_08_18_000001_add_onboarding_to_clinics_table	2
43	2026_08_26_000001_add_login_lock_to_users_table	2
44	2026_08_26_000002_add_login_audit_index_to_activity_log	2
45	2026_09_02_000001_add_expires_at_index_to_oauth_tables	2
46	2026_09_06_000001_create_undeliverable_addresses_table	2
47	2026_09_10_000001_drop_pulse_tables	2
48	2026_09_15_000001_create_ml_feature_snapshots_table	2
49	2026_09_21_000001_add_age_restriction_to_procedures_table	2
50	2026_09_21_000001_ignore_soft_deleted_in_resource_name_uniqueness	2
51	2026_09_21_000002_add_clinic_date_index_to_ml_feature_snapshots_table	2
52	2026_09_22_000001_create_maintenance_windows_table	2
53	2026_09_22_000001_create_ml_procedure_sequences_table	2
54	2026_09_22_000002_create_client_alerts_table	2
55	2026_09_22_000003_add_notification_preferences_to_clinics_table	2
56	2026_09_22_000004_create_client_notes_table	2
57	2026_09_22_000005_create_client_documents_table	2
58	2026_09_24_000001_add_is_vip_to_users_table	2
59	2026_09_25_000001_add_category_to_procedures_table	2
60	2026_09_28_000001_expunge_pii_from_activity_log_of_anonymized_subjects	2
61	2026_09_29_000001_create_professional_profiles_table	2
62	2026_09_29_000002_create_professional_absences_table	2
63	2026_10_02_000001_expunge_cancellation_reason_from_activity_log_of_anonymized_subjects	2
64	2026_10_06_000001_add_pending_email_to_users_table	2
65	2026_10_07_000001_create_appointment_equipment_table	2
66	2026_10_07_000002_drop_equipment_id_from_appointments_and_procedures	2
67	2026_10_08_000001_add_trial_access_to_clinics_table	2
68	2026_10_08_000002_add_setup_guide_marks_to_clinics_and_users_tables	2
69	2026_10_08_000003_create_clinic_registration_intents_table	2
70	2026_10_09_000001_add_terms_acceptance_to_clinics_table	2
71	2026_10_09_000002_create_portal_registration_intents_table	2
72	2026_10_09_000003_create_pending_file_deletions_table	2
73	2026_10_09_000004_create_trial_fingerprints_table	2
74	2026_10_10_000001_create_billing_prices_table	2
75	2026_10_10_000002_create_clinic_subscriptions_table	2
76	2026_10_10_000003_add_founder_pricing_to_clinics_table	2
77	2026_10_10_000004_grant_legacy_subscriptions_to_active_clinics	2
78	2026_10_10_000005_add_financial_module_since_to_clinics_table	2
79	2026_10_13_000001_create_billing_checkouts_table	2
80	2026_10_13_000002_create_billing_payments_table	2
81	2026_10_13_000003_create_billing_webhook_events_table	2
82	2026_10_13_000004_add_reversal_to_billing_payments_table	2
83	2026_10_13_000005_add_gateway_payment_id_index_to_billing_payments_table	2
84	2026_10_13_000006_add_plan_change_to_billing_tables	2
85	2026_10_13_000007_add_cancellation_to_clinic_subscriptions_table	2
86	2026_10_13_000008_add_billing_price_id_to_billing_payments_table	2
87	2026_10_13_000009_create_clinic_notice_marks_table	2
\.


--
-- Name: migrations_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.migrations_id_seq', 87, true);


--
-- PostgreSQL database dump complete
--

\unrestrict MQuJg8WO4YSXuL8zaNmuZpU1X5PuWigBDaCI8yaA6OeW7jx2gbgLxMW4gqQZ0OH

