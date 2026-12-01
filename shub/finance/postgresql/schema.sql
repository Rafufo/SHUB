-- Ledger schema based on GAzie 9.13 and the SHUB subledgers.
CREATE SCHEMA shub_ledger;
CREATE FUNCTION shub_ledger.organization() RETURNS uuid LANGUAGE sql STABLE AS $$ SELECT nullif(current_setting('shub.organization', true), '')::uuid $$;
CREATE FUNCTION shub_ledger.if(boolean, anycompatible, anycompatible) RETURNS anycompatible LANGUAGE sql IMMUTABLE AS $$ SELECT CASE WHEN $1 THEN $2 ELSE $3 END $$;
CREATE FUNCTION shub_ledger.year(date) RETURNS integer LANGUAGE sql IMMUTABLE STRICT AS $$ SELECT extract(year from $1)::integer $$;

CREATE TABLE shub_ledger."gaz_001aliiva" (
    "codice" integer NOT NULL DEFAULT 0,
    "tipiva" varchar(1) NOT NULL DEFAULT '',
    "operation_type" varchar(15) NOT NULL DEFAULT '',
    "aliquo" decimal(3,1) DEFAULT 0.0,
    "taxstamp" integer NOT NULL DEFAULT 0,
    "fae_natura" varchar(4) NOT NULL DEFAULT '',
    "descri" varchar(50) NOT NULL DEFAULT '',
    "status" varchar(10),
    "annota" varchar(255),
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, "codice"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001aliiva" (organization_id, "aliquo");
CREATE INDEX ON shub_ledger."gaz_001aliiva" (organization_id, "tipiva");
ALTER TABLE shub_ledger."gaz_001aliiva" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001aliiva" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001aliiva" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001artico" (
    "codice" varchar(32) NOT NULL DEFAULT '',
    "iso_country" varchar(2) NOT NULL DEFAULT 'IT',
    "descri" varchar(255),
    "id_artico_group" integer NOT NULL DEFAULT 0,
    "lang_id" integer NOT NULL DEFAULT 1,
    "codice_fornitore" varchar(50) NOT NULL DEFAULT '',
    "id_assets" integer NOT NULL DEFAULT 0,
    "ref_ecommerce_id_product" varchar(150) DEFAULT '',
    "sort_order" integer NOT NULL DEFAULT 0,
    "custom_field" text,
    "ecomm_option_attribute" varchar(255) NOT NULL DEFAULT '',
    "quality" varchar(50) NOT NULL DEFAULT '',
    "ordinabile" varchar(1) NOT NULL DEFAULT '',
    "movimentabile" varchar(1) NOT NULL DEFAULT '',
    "good_or_service" integer NOT NULL DEFAULT 0,
    "lot_or_serial" integer NOT NULL DEFAULT 0,
    "image" bytea,
    "barcode" varchar(64) NOT NULL DEFAULT '',
    "unimis" varchar(3),
    "larghezza" decimal(10,3),
    "lunghezza" decimal(10,3),
    "spessore" decimal(10,3),
    "bending_moment" decimal(8,2),
    "catmer" integer NOT NULL DEFAULT 0,
    "ragstat" varchar(15) NOT NULL DEFAULT '',
    "preacq" decimal(14,5) DEFAULT 0.00000,
    "preve1" decimal(14,5) DEFAULT 0.00000,
    "preve2" decimal(14,5) DEFAULT 0.00000,
    "preve3" decimal(14,5) DEFAULT 0.00000,
    "preve4" decimal(14,5) DEFAULT 0.00000,
    "sconto" decimal(6,3) DEFAULT 0.000,
    "web_mu" varchar(15) NOT NULL DEFAULT '',
    "web_price" decimal(14,5) NOT NULL DEFAULT 0,
    "web_multiplier" decimal(6,3) NOT NULL DEFAULT 0,
    "web_public" smallint NOT NULL DEFAULT 0,
    "depli_public" smallint DEFAULT 0,
    "web_url" varchar(255) NOT NULL DEFAULT '',
    "aliiva" integer,
    "retention_tax" smallint NOT NULL DEFAULT 0,
    "last_cost" decimal(14,5) DEFAULT 0.00000,
    "payroll_tax" smallint NOT NULL DEFAULT 0,
    "scorta" decimal(12,3) DEFAULT 0.000,
    "riordino" decimal(12,3) DEFAULT 0.000,
    "uniacq" varchar(3) NOT NULL DEFAULT '',
    "classif_amb" smallint NOT NULL DEFAULT 0,
    "license_class" varchar(10) NOT NULL DEFAULT '0',
    "maintenance_period" integer NOT NULL DEFAULT 0,
    "durability" integer NOT NULL DEFAULT 0,
    "durability_mu" varchar(1),
    "warranty_days" integer NOT NULL DEFAULT 0,
    "mostra_qdc" smallint NOT NULL DEFAULT 0,
    "peso_specifico" decimal(12,3) DEFAULT 0.000,
    "volume_specifico" decimal(12,3) NOT NULL DEFAULT 0,
    "dose_massima" decimal(8,3) NOT NULL DEFAULT 0.000,
    "rame_metallico" decimal(8,3) NOT NULL DEFAULT 0.000,
    "perc_n" decimal(3,1),
    "perc_p" decimal(3,1),
    "perc_k" decimal(3,1),
    "tempo_sospensione" integer NOT NULL DEFAULT 0,
    "sian" integer NOT NULL DEFAULT 0,
    "id_reg" integer NOT NULL DEFAULT 0,
    "pack_units" smallint NOT NULL DEFAULT 0,
    "codcon" integer NOT NULL DEFAULT 0,
    "id_cost" integer NOT NULL DEFAULT 0,
    "annota" varchar(50),
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    "clfoco" varchar(15),
    "last_used" date,
    PRIMARY KEY (organization_id, "codice", "iso_country"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "catmer");
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "clfoco");
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "codice");
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "id_artico_group");
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "id_assets");
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "id_reg");
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "ragstat");
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "ref_ecommerce_id_product");
CREATE INDEX ON shub_ledger."gaz_001artico" (organization_id, "sort_order");
ALTER TABLE shub_ledger."gaz_001artico" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001artico" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001artico" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001assets" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "id_movcon" integer NOT NULL DEFAULT 0,
    "type_mov" integer NOT NULL DEFAULT 0,
    "descri" varchar(100) NOT NULL DEFAULT '',
    "codice_artico" varchar(32) NOT NULL DEFAULT '',
    "sort_order" integer NOT NULL DEFAULT 0,
    "install_date" date,
    "codice_campi" integer NOT NULL DEFAULT 0,
    "hostpath" varchar(200) NOT NULL DEFAULT '',
    "username" varchar(50) NOT NULL DEFAULT '',
    "password" varchar(50) NOT NULL DEFAULT '',
    "linkmode" varchar(15) NOT NULL DEFAULT '',
    "conn_status" varchar(10) NOT NULL DEFAULT '',
    "last_conn" timestamp,
    "unimis" varchar(3) NOT NULL DEFAULT '',
    "quantity" decimal(12,3) NOT NULL DEFAULT 0,
    "a_value" decimal(12,2) NOT NULL DEFAULT 0,
    "pagame" integer NOT NULL DEFAULT 0,
    "ss_amm_min" integer NOT NULL DEFAULT 0,
    "valamm" decimal(5,2) NOT NULL DEFAULT 0.00,
    "acc_fixed_assets" integer NOT NULL DEFAULT 0,
    "acc_found_assets" integer NOT NULL DEFAULT 0,
    "acc_cost_assets" integer NOT NULL DEFAULT 0,
    "id_no_deduct_vat" integer NOT NULL DEFAULT 0,
    "no_deduct_vat_rate" decimal(5,2) NOT NULL DEFAULT 0.00,
    "acc_no_deduct_cost" integer NOT NULL DEFAULT 0,
    "no_deduct_cost_rate" decimal(5,2) NOT NULL DEFAULT 0.00,
    "lost_cost_value" decimal(12,2) NOT NULL DEFAULT 0.00,
    "super_ammort" decimal(12,2) NOT NULL DEFAULT 0.00,
    "custom_field" text,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001assets" (organization_id, "acc_fixed_assets");
CREATE INDEX ON shub_ledger."gaz_001assets" (organization_id, "codice_artico");
CREATE INDEX ON shub_ledger."gaz_001assets" (organization_id, "descri");
CREATE INDEX ON shub_ledger."gaz_001assets" (organization_id, "id_movcon");
CREATE INDEX ON shub_ledger."gaz_001assets" (organization_id, "sort_order");
ALTER TABLE shub_ledger."gaz_001assets" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001assets" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001assets" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001caucon" (
    "codice" varchar(3) NOT NULL DEFAULT '',
    "descri" varchar(50) NOT NULL DEFAULT '',
    "insdoc" integer DEFAULT 0,
    "regiva" integer NOT NULL DEFAULT 0,
    "operat" integer NOT NULL DEFAULT 0,
    "pay_schedule" integer NOT NULL DEFAULT 0,
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, "codice"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
ALTER TABLE shub_ledger."gaz_001caucon" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001caucon" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001caucon" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001caucon_rows" (
    "caucon_cod" varchar(3) NOT NULL DEFAULT '',
    "clfoco_ref" integer NOT NULL DEFAULT 0,
    "type_imp" varchar(1) NOT NULL DEFAULT '',
    "dare_avere" varchar(1) NOT NULL DEFAULT '',
    "n_order" integer NOT NULL DEFAULT 0,
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001caucon_rows" (organization_id);
CREATE INDEX ON shub_ledger."gaz_001caucon_rows" (organization_id, "caucon_cod");
ALTER TABLE shub_ledger."gaz_001caucon_rows" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001caucon_rows" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001caucon_rows" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001clfoco" (
    "codice" integer NOT NULL DEFAULT 0,
    "id_anagra" integer NOT NULL DEFAULT 0,
    "id_customer_group" integer NOT NULL DEFAULT 0,
    "descri" varchar(100),
    "ref_ecommerce_id_customer" varchar(50) DEFAULT '',
    "print_map" smallint NOT NULL DEFAULT 0,
    "external_resp" smallint NOT NULL DEFAULT 0,
    "external_service_descri" varchar(100) NOT NULL DEFAULT '',
    "id_agente" integer NOT NULL DEFAULT 0,
    "banapp" integer NOT NULL DEFAULT 0,
    "portos" integer NOT NULL DEFAULT 0,
    "spediz" integer NOT NULL DEFAULT 0,
    "imball" integer NOT NULL DEFAULT 0,
    "listin" integer NOT NULL DEFAULT 0,
    "destin" varchar(100) NOT NULL DEFAULT '',
    "id_des" integer NOT NULL DEFAULT 0,
    "iban" varchar(32) NOT NULL DEFAULT '0',
    "sia_code" varchar(5) NOT NULL DEFAULT '',
    "cuc_code" varchar(8) NOT NULL DEFAULT '',
    "maxrat" decimal(8,2) DEFAULT 0.00,
    "max_overdraft" decimal(10,2),
    "commercial_reliability" smallint,
    "ragdoc" varchar(1) NOT NULL DEFAULT '',
    "addbol" varchar(1) NOT NULL DEFAULT '',
    "speban" varchar(1) NOT NULL DEFAULT '',
    "spefat" varchar(1) NOT NULL DEFAULT '',
    "stapre" varchar(1) NOT NULL DEFAULT '',
    "codpag" integer NOT NULL DEFAULT 0,
    "sconto" decimal(5,2) DEFAULT 0.00,
    "sconto_rigo" decimal(5,2) DEFAULT 0.00,
    "aliiva" integer NOT NULL DEFAULT 0,
    "ritenuta" decimal(3,1) NOT NULL DEFAULT 0,
    "allegato" smallint NOT NULL DEFAULT 0,
    "cosric" integer NOT NULL DEFAULT 0,
    "ceedar" varchar(8) NOT NULL DEFAULT '',
    "ceeave" varchar(8) NOT NULL DEFAULT '',
    "paymov" varchar(1) NOT NULL DEFAULT '',
    "operation_type" varchar(15) NOT NULL DEFAULT '',
    "id_assets" integer NOT NULL DEFAULT 0,
    "sel4esp_art" smallint DEFAULT 0,
    "status" varchar(10) NOT NULL DEFAULT '',
    "status_sian" integer NOT NULL DEFAULT 0,
    "annota" varchar(3000) NOT NULL DEFAULT '',
    "visannota" varchar(1) NOT NULL DEFAULT 'N',
    "custom_field" text,
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, "codice"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001clfoco" (organization_id, "descri");
CREATE INDEX ON shub_ledger."gaz_001clfoco" (organization_id, "id_agente");
CREATE INDEX ON shub_ledger."gaz_001clfoco" (organization_id, "id_customer_group");
CREATE INDEX ON shub_ledger."gaz_001clfoco" (organization_id, "ref_ecommerce_id_customer");
ALTER TABLE shub_ledger."gaz_001clfoco" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001clfoco" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001clfoco" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001company_config" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "lang_id" integer DEFAULT 1,
    "description" varchar(100) DEFAULT '',
    "var" varchar(100) NOT NULL DEFAULT '',
    "val" varchar(2000),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001company_config" (organization_id, "description");
CREATE INDEX ON shub_ledger."gaz_001company_config" (organization_id, "lang_id");
CREATE INDEX ON shub_ledger."gaz_001company_config" (organization_id, "var");
ALTER TABLE shub_ledger."gaz_001company_config" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001company_config" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001company_config" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001expdoc" (
    "id_exp" integer GENERATED BY DEFAULT AS IDENTITY,
    "id_tes" integer NOT NULL DEFAULT 0,
    "condizionipagamento" varchar(4) NOT NULL DEFAULT '0',
    "modalitapagamento" varchar(4) NOT NULL DEFAULT '',
    "datariferimentoterminipagamento" date,
    "giorniterminipagamento" integer NOT NULL DEFAULT 0,
    "datascadenzapagamento" date,
    "importopagamento" decimal(10,2) NOT NULL DEFAULT 0.00,
    PRIMARY KEY (organization_id, "id_exp"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001expdoc" (organization_id, "datascadenzapagamento");
CREATE INDEX ON shub_ledger."gaz_001expdoc" (organization_id, "id_tes");
ALTER TABLE shub_ledger."gaz_001expdoc" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001expdoc" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001expdoc" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001pagame" (
    "codice" integer NOT NULL DEFAULT 0,
    "descri" varchar(50) NOT NULL DEFAULT '',
    "tippag" varchar(1) NOT NULL DEFAULT '',
    "incaut" integer NOT NULL DEFAULT 0,
    "pagaut" integer DEFAULT 0,
    "tipdec" varchar(1) NOT NULL DEFAULT '',
    "giodec" integer NOT NULL DEFAULT 0,
    "mesesc" integer NOT NULL DEFAULT 0,
    "messuc" integer NOT NULL DEFAULT 0,
    "giosuc" integer NOT NULL DEFAULT 0,
    "numrat" integer NOT NULL DEFAULT 0,
    "tiprat" varchar(1) NOT NULL DEFAULT '0',
    "fae_mode" varchar(4) NOT NULL DEFAULT '',
    "id_bank" integer NOT NULL DEFAULT 0,
    "web_payment_ref" varchar(50) NOT NULL DEFAULT '',
    "annota" varchar(50),
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, "codice"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
ALTER TABLE shub_ledger."gaz_001pagame" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001pagame" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001pagame" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001paymov" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "id_tesdoc_ref" varchar(15) NOT NULL DEFAULT '',
    "id_rigmoc_pay" integer NOT NULL DEFAULT 0,
    "id_rigmoc_doc" integer NOT NULL DEFAULT 0,
    "amount" decimal(11,2) NOT NULL DEFAULT 0,
    "expiry" date,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001paymov" (organization_id, "expiry");
CREATE INDEX ON shub_ledger."gaz_001paymov" (organization_id, "id_rigmoc_doc");
CREATE INDEX ON shub_ledger."gaz_001paymov" (organization_id, "id_rigmoc_pay");
CREATE INDEX ON shub_ledger."gaz_001paymov" (organization_id, "id_tesdoc_ref");
ALTER TABLE shub_ledger."gaz_001paymov" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001paymov" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001paymov" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001rigbro" (
    "id_rig" integer GENERATED BY DEFAULT AS IDENTITY,
    "nrow" integer NOT NULL DEFAULT 0,
    "nrow_linked" integer NOT NULL DEFAULT 0,
    "id_tes" integer NOT NULL DEFAULT 0,
    "tiprig" integer NOT NULL DEFAULT 0,
    "codart" varchar(32) NOT NULL DEFAULT '',
    "codice_fornitore" varchar(50) NOT NULL DEFAULT '',
    "descri" varchar(1000) NOT NULL DEFAULT '',
    "quality" varchar(50) NOT NULL DEFAULT '',
    "id_body_text" integer NOT NULL DEFAULT 0,
    "unimis" varchar(3) NOT NULL DEFAULT '',
    "larghezza" decimal(10,3),
    "lunghezza" decimal(10,3),
    "spessore" decimal(10,3),
    "peso_specifico" decimal(10,3),
    "pezzi" integer,
    "quanti" decimal(14,5),
    "prelis" decimal(14,5) DEFAULT 0.00000,
    "sconto" decimal(6,3) DEFAULT 0.000,
    "codvat" integer NOT NULL DEFAULT 0,
    "pervat" decimal(3,1) DEFAULT 0.0,
    "codric" integer NOT NULL DEFAULT 0,
    "provvigione" decimal(4,2) NOT NULL DEFAULT 0,
    "ritenuta" decimal(3,1) NOT NULL DEFAULT 0,
    "delivery_date" date DEFAULT '2004-01-27',
    "id_doc" integer NOT NULL DEFAULT 0,
    "id_mag" integer NOT NULL DEFAULT 0,
    "id_orderman" integer,
    "id_rigmoc" integer,
    "custom_field" text,
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    "status" varchar(100) NOT NULL DEFAULT '',
    PRIMARY KEY (organization_id, "id_rig"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "codart");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "codice_fornitore");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "id_doc");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "id_mag");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "id_orderman");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "id_rigmoc");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "id_tes");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "nrow");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "nrow_linked");
CREATE INDEX ON shub_ledger."gaz_001rigbro" (organization_id, "tiprig");
ALTER TABLE shub_ledger."gaz_001rigbro" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001rigbro" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001rigbro" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001rigdoc" (
    "id_rig" integer GENERATED BY DEFAULT AS IDENTITY,
    "nrow" integer NOT NULL DEFAULT 0,
    "nrow_linked" integer NOT NULL DEFAULT 0,
    "id_tes" integer NOT NULL DEFAULT 0,
    "tiprig" integer NOT NULL DEFAULT 0,
    "transl_id_ref" integer NOT NULL DEFAULT 0,
    "codart" varchar(32) NOT NULL DEFAULT '',
    "codice_fornitore" varchar(50) NOT NULL DEFAULT '',
    "descri" varchar(1000) NOT NULL DEFAULT '',
    "quality" varchar(50) NOT NULL DEFAULT '',
    "id_body_text" integer NOT NULL DEFAULT 0,
    "unimis" varchar(3) NOT NULL DEFAULT '',
    "larghezza" decimal(10,3),
    "lunghezza" decimal(10,3),
    "spessore" decimal(10,3),
    "peso_specifico" decimal(10,3),
    "pezzi" integer,
    "quanti" decimal(14,5),
    "prelis" decimal(17,8) DEFAULT 0.00000000,
    "sconto" decimal(6,3),
    "codvat" integer NOT NULL DEFAULT 0,
    "pervat" decimal(3,1) DEFAULT 0.0,
    "codric" integer NOT NULL DEFAULT 0,
    "provvigione" decimal(4,2) NOT NULL DEFAULT 0,
    "ritenuta" decimal(3,1) NOT NULL DEFAULT 0,
    "id_order" integer NOT NULL DEFAULT 0,
    "id_mag" integer NOT NULL DEFAULT 0,
    "id_orderman" integer NOT NULL DEFAULT 0,
    "custom_field" text,
    "status" varchar(10) NOT NULL DEFAULT '',
    PRIMARY KEY (organization_id, "id_rig"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "codart");
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "codice_fornitore");
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "id_mag");
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "id_order");
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "id_orderman");
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "id_tes");
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "nrow");
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "nrow_linked");
CREATE INDEX ON shub_ledger."gaz_001rigdoc" (organization_id, "tiprig");
ALTER TABLE shub_ledger."gaz_001rigdoc" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001rigdoc" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001rigdoc" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001rigmoc" (
    "id_rig" integer GENERATED BY DEFAULT AS IDENTITY,
    "id_tes" integer NOT NULL DEFAULT 0,
    "darave" varchar(1) NOT NULL DEFAULT '0',
    "codcon" integer NOT NULL DEFAULT 0,
    "import" decimal(11,2) DEFAULT 0.00,
    "id_orderman" integer NOT NULL DEFAULT 0,
    PRIMARY KEY (organization_id, "id_rig"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001rigmoc" (organization_id, "codcon");
CREATE INDEX ON shub_ledger."gaz_001rigmoc" (organization_id, "id_tes");
ALTER TABLE shub_ledger."gaz_001rigmoc" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001rigmoc" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001rigmoc" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001rigmoi" (
    "id_rig" integer GENERATED BY DEFAULT AS IDENTITY,
    "id_tes" integer NOT NULL DEFAULT 0,
    "tipiva" varchar(1) NOT NULL DEFAULT '0',
    "reverse_charge_idtes" integer NOT NULL DEFAULT 0,
    "operation_type" varchar(15) NOT NULL DEFAULT '',
    "codiva" integer NOT NULL DEFAULT 0,
    "periva" decimal(3,1) DEFAULT 0.0,
    "imponi" decimal(11,2) DEFAULT 0.00,
    "impost" decimal(11,2) DEFAULT 0.00,
    PRIMARY KEY (organization_id, "id_rig"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001rigmoi" (organization_id, "id_tes");
CREATE INDEX ON shub_ledger."gaz_001rigmoi" (organization_id, "reverse_charge_idtes");
ALTER TABLE shub_ledger."gaz_001rigmoi" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001rigmoi" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001rigmoi" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001tesbro" (
    "id_tes" integer GENERATED BY DEFAULT AS IDENTITY,
    "seziva" integer NOT NULL DEFAULT 0,
    "tipdoc" varchar(3) NOT NULL DEFAULT '',
    "tipdoc_buf" varchar(3) NOT NULL DEFAULT '',
    "ref_ecommerce_id_order" varchar(50) DEFAULT '',
    "template" varchar(32) DEFAULT '',
    "email" varchar(50) DEFAULT '',
    "print_total" integer NOT NULL DEFAULT 0,
    "delivery_time" integer NOT NULL DEFAULT 0,
    "day_of_validity" integer NOT NULL DEFAULT 0,
    "datemi" date DEFAULT '2004-01-27',
    "weekday_repeat" integer NOT NULL DEFAULT 0,
    "protoc" integer NOT NULL DEFAULT 0,
    "numdoc" bigint NOT NULL DEFAULT 0,
    "numfat" varchar(20) NOT NULL DEFAULT '0',
    "datfat" date DEFAULT '2004-01-27',
    "clfoco" integer NOT NULL DEFAULT 0,
    "pagame" integer NOT NULL DEFAULT 0,
    "banapp" integer NOT NULL DEFAULT 0,
    "vettor" integer NOT NULL DEFAULT 0,
    "listin" integer NOT NULL DEFAULT 0,
    "destin" varchar(100) NOT NULL DEFAULT '',
    "id_des" integer NOT NULL DEFAULT 0,
    "id_des_same_company" integer NOT NULL DEFAULT 0,
    "spediz" varchar(50) NOT NULL DEFAULT '',
    "portos" varchar(50) NOT NULL DEFAULT '',
    "imball" varchar(50) NOT NULL DEFAULT '',
    "traspo" decimal(6,2) DEFAULT 0.00,
    "speban" decimal(6,2) DEFAULT 0.00,
    "spevar" decimal(6,2) DEFAULT 0.00,
    "round_stamp" smallint NOT NULL DEFAULT 5,
    "cauven" integer NOT NULL DEFAULT 0,
    "caucon" varchar(3) NOT NULL DEFAULT '',
    "caumag" integer NOT NULL DEFAULT 0,
    "id_agente" integer NOT NULL DEFAULT 0,
    "id_parent_doc" integer NOT NULL DEFAULT 0,
    "sconto" decimal(5,2) DEFAULT 0.00,
    "expense_vat" integer NOT NULL DEFAULT 0,
    "stamp" decimal(6,2) NOT NULL DEFAULT 0,
    "taxstamp" decimal(5,2) NOT NULL DEFAULT 0,
    "virtual_taxstamp" smallint NOT NULL DEFAULT 0,
    "net_weight" decimal(12,2) NOT NULL DEFAULT 0,
    "gross_weight" decimal(12,2) NOT NULL DEFAULT 0,
    "units" integer NOT NULL DEFAULT 0,
    "volume" decimal(8,2) NOT NULL DEFAULT 0,
    "initra" timestamp DEFAULT '2004-01-27 18:20:00',
    "id_signature" integer,
    "geneff" varchar(1) NOT NULL DEFAULT '',
    "id_contract" integer NOT NULL DEFAULT 0,
    "id_con" integer NOT NULL DEFAULT 0,
    "id_orderman" integer NOT NULL DEFAULT 0,
    "status" varchar(10) NOT NULL DEFAULT '',
    "custom_field" text,
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, "id_tes"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "clfoco");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "id_con");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "id_contract");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "id_orderman");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "datemi");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "seziva");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "numdoc");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "ref_ecommerce_id_order");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "tipdoc");
CREATE INDEX ON shub_ledger."gaz_001tesbro" (organization_id, "tipdoc_buf");
ALTER TABLE shub_ledger."gaz_001tesbro" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001tesbro" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001tesbro" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001tesdoc" (
    "id_tes" integer GENERATED BY DEFAULT AS IDENTITY,
    "seziva" integer NOT NULL DEFAULT 0,
    "tipdoc" varchar(3) NOT NULL DEFAULT '',
    "tipdoc_buf" varchar(3) NOT NULL DEFAULT '',
    "ddt_type" varchar(1) NOT NULL DEFAULT '',
    "id_doc_ritorno" integer NOT NULL DEFAULT 0,
    "template" varchar(32) DEFAULT '',
    "email" varchar(50) DEFAULT '',
    "datemi" date DEFAULT '2004-01-27',
    "weekday_repeat" integer NOT NULL DEFAULT 0,
    "data_ordine" date DEFAULT '2004-01-27',
    "protoc" integer NOT NULL DEFAULT 0,
    "numdoc" integer NOT NULL DEFAULT 0,
    "numfat" varchar(20) NOT NULL DEFAULT '0',
    "datfat" date DEFAULT '2004-01-27',
    "clfoco" integer NOT NULL DEFAULT 0,
    "pagame" integer NOT NULL DEFAULT 0,
    "ragbol" integer NOT NULL DEFAULT 0,
    "banapp" integer NOT NULL DEFAULT 0,
    "vettor" integer NOT NULL DEFAULT 0,
    "listin" integer NOT NULL DEFAULT 0,
    "destin" varchar(100) NOT NULL DEFAULT '',
    "id_des" integer NOT NULL DEFAULT 0,
    "id_des_same_company" integer NOT NULL DEFAULT 0,
    "spediz" varchar(50) NOT NULL DEFAULT '',
    "portos" varchar(50) NOT NULL DEFAULT '',
    "imball" varchar(50) NOT NULL DEFAULT '',
    "traspo" decimal(6,2) DEFAULT 0.00,
    "speban" decimal(6,2) DEFAULT 0.00,
    "spevar" decimal(6,2) DEFAULT 0.00,
    "round_stamp" smallint NOT NULL DEFAULT 5,
    "cauven" integer NOT NULL DEFAULT 0,
    "caucon" varchar(3) NOT NULL DEFAULT '',
    "caumag" integer NOT NULL DEFAULT 0,
    "id_agente" integer NOT NULL DEFAULT 0,
    "id_parent_doc" integer NOT NULL DEFAULT 0,
    "sconto" decimal(5,2) DEFAULT 0.00,
    "expense_vat" integer NOT NULL DEFAULT 0,
    "stamp" decimal(6,2) NOT NULL DEFAULT 0,
    "taxstamp" decimal(5,2) NOT NULL DEFAULT 0,
    "virtual_taxstamp" smallint NOT NULL DEFAULT 0,
    "net_weight" decimal(12,2) NOT NULL DEFAULT 0,
    "gross_weight" decimal(12,2) NOT NULL DEFAULT 0,
    "units" integer NOT NULL DEFAULT 0,
    "volume" decimal(8,2) NOT NULL DEFAULT 0,
    "initra" timestamp DEFAULT '2004-01-27 18:20:00',
    "geneff" varchar(1) NOT NULL DEFAULT '',
    "id_contract" integer NOT NULL DEFAULT 0,
    "id_con" integer NOT NULL DEFAULT 0,
    "datreg" date,
    "fattura_elettronica_zip_package" varchar(100),
    "fattura_elettronica_original_name" varchar(100),
    "fattura_elettronica_original_content" bytea,
    "fattura_elettronica_reinvii" integer DEFAULT 0,
    "status" varchar(10) NOT NULL DEFAULT '',
    "custom_field" text,
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, "id_tes"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "clfoco");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "datemi");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "datfat");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "datreg");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "ddt_type");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "fattura_elettronica_zip_package");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "id_con");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "id_contract");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "protoc");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "seziva");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "numfat");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "tipdoc");
CREATE INDEX ON shub_ledger."gaz_001tesdoc" (organization_id, "tipdoc_buf");
ALTER TABLE shub_ledger."gaz_001tesdoc" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001tesdoc" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001tesdoc" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_001tesmov" (
    "id_tes" integer GENERATED BY DEFAULT AS IDENTITY,
    "caucon" varchar(3) NOT NULL DEFAULT '',
    "caucon_buf" varchar(3) NOT NULL DEFAULT '',
    "descri" varchar(100) NOT NULL DEFAULT '',
    "notess" text,
    "datreg" date DEFAULT '2004-01-27',
    "datliq" date DEFAULT '2004-01-27',
    "seziva" integer NOT NULL DEFAULT 0,
    "id_doc" integer NOT NULL DEFAULT 0,
    "protoc" integer NOT NULL DEFAULT 0,
    "numdoc" varchar(20) NOT NULL DEFAULT '0',
    "datdoc" date DEFAULT '2004-01-27',
    "clfoco" integer NOT NULL DEFAULT 0,
    "regiva" varchar(1) NOT NULL DEFAULT '',
    "operat" integer NOT NULL DEFAULT 0,
    "libgio" varchar(1) NOT NULL DEFAULT '',
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, "id_tes"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_001tesmov" (organization_id, "caucon");
CREATE INDEX ON shub_ledger."gaz_001tesmov" (organization_id, "caucon_buf");
CREATE INDEX ON shub_ledger."gaz_001tesmov" (organization_id, "clfoco");
CREATE INDEX ON shub_ledger."gaz_001tesmov" (organization_id, "datliq");
CREATE INDEX ON shub_ledger."gaz_001tesmov" (organization_id, "datreg");
ALTER TABLE shub_ledger."gaz_001tesmov" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_001tesmov" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_001tesmov" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_anagra" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "ragso1" varchar(50) NOT NULL DEFAULT '',
    "ragso2" varchar(50) NOT NULL DEFAULT '',
    "sedleg" varchar(100) NOT NULL DEFAULT '',
    "legrap_pf_nome" varchar(60) NOT NULL DEFAULT '',
    "legrap_pf_cognome" varchar(60) NOT NULL DEFAULT '',
    "legrap_pf_luonas" varchar(60) NOT NULL DEFAULT '',
    "legrap_pf_pronas" varchar(2) NOT NULL DEFAULT '',
    "legrap_pf_datnas" date,
    "legrap_pf_codfis" varchar(16) NOT NULL DEFAULT '',
    "fiscal_rapresentative_id" integer NOT NULL DEFAULT 0,
    "sexper" varchar(1) NOT NULL DEFAULT '',
    "id_forgiu" integer,
    "datnas" date DEFAULT '1900-01-01',
    "luonas" varchar(50) NOT NULL DEFAULT '',
    "pronas" varchar(2) NOT NULL DEFAULT '',
    "counas" varchar(3) NOT NULL DEFAULT '',
    "indspe" varchar(60) NOT NULL DEFAULT '',
    "capspe" varchar(10) NOT NULL DEFAULT '',
    "citspe" varchar(60) NOT NULL DEFAULT '',
    "prospe" varchar(2) NOT NULL DEFAULT '',
    "country" varchar(3) NOT NULL DEFAULT '',
    "id_currency" integer NOT NULL DEFAULT 0,
    "id_language" integer NOT NULL DEFAULT 0,
    "latitude" decimal(9,6) NOT NULL DEFAULT 0,
    "longitude" decimal(9,6) NOT NULL DEFAULT 0,
    "telefo" varchar(50) NOT NULL DEFAULT '',
    "fax" varchar(32) NOT NULL DEFAULT '',
    "cell" varchar(32) NOT NULL DEFAULT '',
    "codfis" varchar(16) NOT NULL DEFAULT '',
    "pariva" varchar(28) NOT NULL DEFAULT '0',
    "cod_ateco" integer,
    "fiscal_reg" varchar(4),
    "fe_cod_univoco" varchar(7) NOT NULL DEFAULT '',
    "e_mail" varchar(60) NOT NULL DEFAULT '',
    "e_mail2" varchar(60) NOT NULL DEFAULT '',
    "pec_email" varchar(60) NOT NULL DEFAULT '',
    "fatt_email" smallint NOT NULL DEFAULT 0,
    "id_sian" integer,
    "custom_field" text,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."gaz_anagra" (organization_id, "ragso1");
CREATE INDEX ON shub_ledger."gaz_anagra" (organization_id, "ragso2");
ALTER TABLE shub_ledger."gaz_anagra" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_anagra" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_anagra" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_aziend" (
    "codice" integer NOT NULL DEFAULT 0,
    "ragso1" varchar(50) NOT NULL DEFAULT '',
    "ragso2" varchar(50) NOT NULL DEFAULT '',
    "image" bytea,
    "sedleg" varchar(100) NOT NULL DEFAULT '',
    "legrap_pf_nome" varchar(60) NOT NULL DEFAULT '',
    "legrap_pf_cognome" varchar(60) NOT NULL DEFAULT '',
    "rea_ufficio" varchar(2) NOT NULL DEFAULT '',
    "rea_numero" varchar(20) NOT NULL DEFAULT '',
    "rea_capitale" decimal(10,2),
    "rea_socio" varchar(2) NOT NULL DEFAULT '',
    "rea_stato" varchar(2) NOT NULL DEFAULT '',
    "sexper" varchar(1) NOT NULL DEFAULT '',
    "datnas" date DEFAULT '1900-01-01',
    "order_type" varchar(3) NOT NULL DEFAULT '',
    "luonas" varchar(50) NOT NULL DEFAULT '',
    "pronas" varchar(2) NOT NULL DEFAULT '',
    "indspe" varchar(50) NOT NULL DEFAULT '',
    "capspe" varchar(10) NOT NULL DEFAULT '',
    "citspe" varchar(50) NOT NULL DEFAULT '',
    "prospe" varchar(2) NOT NULL DEFAULT '',
    "country" varchar(2) NOT NULL DEFAULT '',
    "id_currency" integer NOT NULL DEFAULT 0,
    "id_language" integer NOT NULL DEFAULT 0,
    "telefo" varchar(50) NOT NULL DEFAULT '',
    "fax" varchar(32) NOT NULL DEFAULT '',
    "codfis" varchar(16) NOT NULL DEFAULT '',
    "pariva" varchar(12),
    "pec" varchar(50) NOT NULL DEFAULT 'gazie@pecazienda.it',
    "e_mail" varchar(50) NOT NULL DEFAULT '',
    "web_url" varchar(255) NOT NULL DEFAULT '',
    "gazsynchro" varchar(100) NOT NULL DEFAULT '',
    "cod_ateco" integer NOT NULL DEFAULT 0,
    "regime" varchar(1) NOT NULL DEFAULT '',
    "fiscal_reg" varchar(4) NOT NULL DEFAULT '',
    "amm_min" varchar(20) NOT NULL DEFAULT '',
    "fae_tipo_cassa" varchar(4) NOT NULL DEFAULT '',
    "ra_cassa" smallint,
    "vat_susp" smallint NOT NULL DEFAULT 0,
    "decimal_quantity" integer NOT NULL DEFAULT 0,
    "decimal_price" integer NOT NULL DEFAULT 0,
    "stock_eval_method" integer NOT NULL DEFAULT 0,
    "mascli" integer NOT NULL DEFAULT 0,
    "masfor" integer NOT NULL DEFAULT 0,
    "masban" integer NOT NULL DEFAULT 0,
    "mas_fixed_assets" integer NOT NULL DEFAULT 0,
    "mas_found_assets" integer NOT NULL DEFAULT 0,
    "mas_cost_assets" integer NOT NULL DEFAULT 0,
    "lost_cost_assets" integer NOT NULL DEFAULT 0,
    "super_amm_account" integer NOT NULL DEFAULT 0,
    "super_amm_rate" decimal(4,1) NOT NULL DEFAULT 40.0,
    "min_rate_deprec" decimal(4,1) NOT NULL DEFAULT 0.0,
    "capital_gains_account" integer NOT NULL DEFAULT 0,
    "capital_loss_account" integer NOT NULL DEFAULT 0,
    "mas_staff" integer NOT NULL DEFAULT 0,
    "cassa_" integer NOT NULL DEFAULT 0,
    "ivaacq" integer NOT NULL DEFAULT 0,
    "ivaven" integer NOT NULL DEFAULT 0,
    "ivacor" integer NOT NULL DEFAULT 0,
    "ivaera" integer NOT NULL DEFAULT 0,
    "split_payment" integer NOT NULL DEFAULT 0,
    "impven" integer NOT NULL DEFAULT 0,
    "imptra" integer NOT NULL DEFAULT 0,
    "impimb" integer NOT NULL DEFAULT 0,
    "impspe" integer NOT NULL DEFAULT 0,
    "impvar" integer NOT NULL DEFAULT 0,
    "boleff" integer NOT NULL DEFAULT 0,
    "omaggi" integer NOT NULL DEFAULT 0,
    "sales_return" integer NOT NULL DEFAULT 0,
    "impacq" integer NOT NULL DEFAULT 0,
    "cost_tra" integer NOT NULL DEFAULT 0,
    "cost_imb" integer NOT NULL DEFAULT 0,
    "cost_var" integer NOT NULL DEFAULT 0,
    "purchases_return" integer NOT NULL DEFAULT 0,
    "latitude" decimal(8,5) NOT NULL DEFAULT 0,
    "longitude" decimal(8,5) NOT NULL DEFAULT 0,
    "coriba" integer NOT NULL DEFAULT 0,
    "cotrat" integer NOT NULL DEFAULT 0,
    "cocamb" integer NOT NULL DEFAULT 0,
    "c_ritenute" integer NOT NULL DEFAULT 0,
    "c_ritenute_autonomi" integer NOT NULL DEFAULT 0,
    "c_payroll_tax" integer NOT NULL DEFAULT 0,
    "closing_balance" integer NOT NULL DEFAULT 0,
    "economic_result" integer NOT NULL DEFAULT 0,
    "operating_profit" integer NOT NULL DEFAULT 0,
    "operating_losses" integer NOT NULL DEFAULT 0,
    "opening_balance" integer NOT NULL DEFAULT 0,
    "ritenuta" decimal(3,1) NOT NULL DEFAULT 0,
    "payroll_tax" decimal(3,1) NOT NULL DEFAULT 0,
    "acciva" decimal(4,1) DEFAULT 0.0,
    "taxstamp_limit" decimal(5,2) NOT NULL DEFAULT 0,
    "taxstamp" decimal(5,2) NOT NULL DEFAULT 0,
    "perbol" decimal(5,2) DEFAULT 0.00,
    "taxstamp_vat" integer NOT NULL DEFAULT 0,
    "taxstamp_account" integer NOT NULL DEFAULT 0,
    "round_bol" smallint NOT NULL DEFAULT 0,
    "virtual_taxstamp" smallint NOT NULL DEFAULT 0,
    "virtual_stamp_auth_prot" varchar(14) NOT NULL DEFAULT '',
    "virtual_stamp_auth_date" date,
    "causale_pagam_770" varchar(1) NOT NULL DEFAULT '',
    "sperib" decimal(5,2) DEFAULT 0.00,
    "desez1" varchar(50) NOT NULL DEFAULT '',
    "desez2" varchar(50) NOT NULL DEFAULT '',
    "desez3" varchar(50) NOT NULL DEFAULT '',
    "desez4" varchar(50) NOT NULL DEFAULT '',
    "desez5" varchar(50) NOT NULL DEFAULT '',
    "desez6" varchar(50) NOT NULL DEFAULT '',
    "desez7" varchar(50) NOT NULL DEFAULT '',
    "desez8" varchar(50) NOT NULL DEFAULT '',
    "desez9" varchar(50) NOT NULL DEFAULT 'AUTOFATTURE - REVERSE CHARGE',
    "reverse_charge_sez" integer NOT NULL DEFAULT 9,
    "fatimm" varchar(1) NOT NULL DEFAULT '',
    "artsea" varchar(1) NOT NULL DEFAULT '',
    "template" varchar(50) NOT NULL DEFAULT '',
    "colore" varchar(6) NOT NULL DEFAULT '',
    "conmag" integer NOT NULL DEFAULT 0,
    "ivam_t" varchar(1) NOT NULL DEFAULT '',
    "interessi" decimal(3,1) NOT NULL DEFAULT 0,
    "preeminent_vat" integer NOT NULL DEFAULT 0,
    "adminid" varchar(20) NOT NULL DEFAULT '',
    "last_modified" timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (organization_id, "codice"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
ALTER TABLE shub_ledger."gaz_aziend" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_aziend" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_aziend" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_config" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "description" varchar(100) DEFAULT '',
    "variable" varchar(100) NOT NULL DEFAULT '',
    "cvalue" varchar(2000) DEFAULT '',
    "weight" decimal(10,0) DEFAULT 0,
    "show" smallint DEFAULT 0,
    "last_modified" timestamp,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."gaz_config" (organization_id, "variable");
ALTER TABLE shub_ledger."gaz_config" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_config" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_config" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."gaz_country" (
    "iso" varchar(2) NOT NULL DEFAULT '',
    "name" varchar(80) NOT NULL DEFAULT '',
    "iso3" varchar(3),
    "postal_code_length" integer NOT NULL DEFAULT 0,
    "iban_prefix" varchar(2) NOT NULL DEFAULT '',
    "iban_lenght" integer NOT NULL DEFAULT 0,
    "bank_code_pos" smallint NOT NULL DEFAULT 0,
    "bank_code_lenght" smallint NOT NULL DEFAULT 0,
    "bank_code_fix" smallint NOT NULL DEFAULT 0,
    "bank_code_alpha" smallint NOT NULL DEFAULT 0,
    "account_number_pos" smallint NOT NULL DEFAULT 0,
    "account_number_lenght" smallint NOT NULL DEFAULT 0,
    "account_number_fix" smallint NOT NULL DEFAULT 0,
    "account_number_alpha" smallint NOT NULL DEFAULT 0,
    "vat_number_lenght" smallint NOT NULL DEFAULT 0,
    "vat_number_alpha" smallint NOT NULL DEFAULT 0,
    "black_list" integer NOT NULL DEFAULT 0,
    "istat_continent" integer NOT NULL DEFAULT 0,
    "istat_area" integer NOT NULL DEFAULT 0,
    "istat_country" integer NOT NULL DEFAULT 0,
    "cod_agenzia_entrate" integer NOT NULL DEFAULT 0,
    "istat_name" varchar(100) NOT NULL DEFAULT '',
    "iana" varchar(4) NOT NULL DEFAULT '',
    "un_vehicle" varchar(3) NOT NULL DEFAULT '',
    PRIMARY KEY (organization_id, "iso"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
ALTER TABLE shub_ledger."gaz_country" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."gaz_country" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."gaz_country" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_activity" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "title" varchar(90) NOT NULL,
    "starts" date NOT NULL,
    "capacity" integer NOT NULL,
    "price" decimal(10,2) NOT NULL,
    "vat" integer,
    "account" integer,
    "term" integer,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
ALTER TABLE shub_ledger."shub_activity" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_activity" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_activity" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_award" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "project" varchar(100) NOT NULL,
    "funder" varchar(100) NOT NULL,
    "act_ref" varchar(80) NOT NULL,
    "awarded" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "account" integer NOT NULL,
    "conditions_text" varchar(250) NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_award" (organization_id, "funder", "act_ref");
ALTER TABLE shub_ledger."shub_award" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_award" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_award" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_award_change" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "award" integer NOT NULL,
    "effective" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "reference_text" varchar(160) NOT NULL,
    "evidence" varchar(36) NOT NULL,
    "actor" varchar(20) NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_award_change" (organization_id, "award", "reference_text");
ALTER TABLE shub_ledger."shub_award_change" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_award_change" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_award_change" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_award_cost" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "award" integer NOT NULL,
    "doc" integer NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "basis" varchar(160) NOT NULL,
    "actor" varchar(20) NOT NULL,
    "created" timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "withdrawn_by" varchar(20),
    "withdraw_reason" varchar(160),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."shub_award_cost" (organization_id, "award");
CREATE INDEX ON shub_ledger."shub_award_cost" (organization_id, "doc");
ALTER TABLE shub_ledger."shub_award_cost" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_award_cost" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_award_cost" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_award_part" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "award" integer NOT NULL,
    "seq" integer NOT NULL,
    "label" varchar(80) NOT NULL,
    "due" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_award_part" (organization_id, "award", "seq");
ALTER TABLE shub_ledger."shub_award_part" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_award_part" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_award_part" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_award_payment" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "part" integer NOT NULL,
    "paid" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "treasury" integer NOT NULL,
    "reference_text" varchar(100) NOT NULL,
    "entry_id" integer NOT NULL,
    "reversal" integer,
    "reversed_on" date,
    "reason" varchar(160),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_award_payment" (organization_id, "entry_id");
CREATE INDEX ON shub_ledger."shub_award_payment" (organization_id, "part");
CREATE UNIQUE INDEX ON shub_ledger."shub_award_payment" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_award_payment" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_award_payment" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_award_payment" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_award_return" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "award" integer NOT NULL,
    "paid" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "treasury" integer NOT NULL,
    "reference_text" varchar(100) NOT NULL,
    "evidence" varchar(36) NOT NULL,
    "entry_id" integer NOT NULL,
    "reversal" integer,
    "reversed_on" date,
    "reason" varchar(160),
    "reverse_evidence" varchar(36),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_award_return" (organization_id, "award", "reference_text");
CREATE UNIQUE INDEX ON shub_ledger."shub_award_return" (organization_id, "entry_id");
CREATE UNIQUE INDEX ON shub_ledger."shub_award_return" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_award_return" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_award_return" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_award_return" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_booking" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "activity" integer NOT NULL,
    "participant" varchar(80) NOT NULL,
    "person_ref" varchar(40) NOT NULL,
    "payer" integer,
    "active" smallint DEFAULT 1,
    "cancel_reason" varchar(150),
    "invoice" integer,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_booking" (organization_id, "activity", "person_ref", "active");
CREATE UNIQUE INDEX ON shub_ledger."shub_booking" (organization_id, "invoice");
ALTER TABLE shub_ledger."shub_booking" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_booking" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_booking" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_booking_refund" (
    "booking" integer NOT NULL,
    "credit" integer NOT NULL,
    "entry" integer NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "paid" date NOT NULL,
    "reference" varchar(100) NOT NULL,
    PRIMARY KEY (organization_id, "booking"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_booking_refund" (organization_id, "credit");
CREATE UNIQUE INDEX ON shub_ledger."shub_booking_refund" (organization_id, "entry");
ALTER TABLE shub_ledger."shub_booking_refund" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_booking_refund" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_booking_refund" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_fee" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "member_id" integer NOT NULL,
    "plan_id" integer NOT NULL,
    "yr" smallint NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_fee" (organization_id, "member_id", "yr");
CREATE INDEX ON shub_ledger."shub_fee" (organization_id, "plan_id");
ALTER TABLE shub_ledger."shub_fee" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_fee" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_fee" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_fee_plan" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "yr" smallint NOT NULL,
    "category" varchar(50) NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "due" date NOT NULL,
    "revenue" integer NOT NULL,
    "decision_ref" varchar(100) NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_fee_plan" (organization_id, "yr", "category");
ALTER TABLE shub_ledger."shub_fee_plan" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_fee_plan" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_fee_plan" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_fee_receipt" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "fee_id" integer NOT NULL,
    "entry_id" integer NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "paid" date NOT NULL,
    "treasury" integer NOT NULL,
    "reversal" integer,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_fee_receipt" (organization_id, "entry_id");
CREATE INDEX ON shub_ledger."shub_fee_receipt" (organization_id, "fee_id");
CREATE UNIQUE INDEX ON shub_ledger."shub_fee_receipt" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_fee_receipt" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_fee_receipt" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_fee_receipt" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_gift" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "purpose_id" integer NOT NULL,
    "person_id" integer,
    "donor" varchar(100) NOT NULL,
    "tax" varchar(16) NOT NULL,
    "note" varchar(180) NOT NULL,
    "paid" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "treasury" integer NOT NULL,
    "entry_id" integer NOT NULL,
    "reversal" integer,
    "reversed_on" date,
    "reason" varchar(180),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_gift" (organization_id, "entry_id");
CREATE INDEX ON shub_ledger."shub_gift" (organization_id, "paid");
CREATE INDEX ON shub_ledger."shub_gift" (organization_id, "purpose_id");
CREATE UNIQUE INDEX ON shub_ledger."shub_gift" (organization_id, "reversal");
CREATE INDEX ON shub_ledger."shub_gift" (organization_id, "reversed_on");
ALTER TABLE shub_ledger."shub_gift" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_gift" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_gift" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_gift_purpose" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "label" varchar(100) NOT NULL,
    "restricted" smallint NOT NULL,
    "account" integer NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_gift_purpose" (organization_id, "label");
ALTER TABLE shub_ledger."shub_gift_purpose" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_gift_purpose" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_gift_purpose" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_loan" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "lender" varchar(100) NOT NULL,
    "contract_ref" varchar(80) NOT NULL,
    "received" date NOT NULL,
    "capital" decimal(11,2) NOT NULL,
    "debt_account" integer NOT NULL,
    "interest_account" integer NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_loan" (organization_id, "lender", "contract_ref");
ALTER TABLE shub_ledger."shub_loan" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_loan" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_loan" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_loan_due" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "loan" integer NOT NULL,
    "seq" integer NOT NULL,
    "due" date NOT NULL,
    "capital" decimal(11,2) NOT NULL,
    "interest" decimal(11,2) NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_loan_due" (organization_id, "loan", "seq");
ALTER TABLE shub_ledger."shub_loan_due" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_loan_due" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_loan_due" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_loan_move" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "loan" integer NOT NULL,
    "part" integer,
    "posted" date NOT NULL,
    "capital" decimal(11,2) NOT NULL,
    "interest" decimal(11,2) NOT NULL,
    "treasury" integer NOT NULL,
    "entry_id" integer NOT NULL,
    "reversal" integer,
    "reversed_on" date,
    "reason" varchar(160),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_loan_move" (organization_id, "entry_id");
CREATE INDEX ON shub_ledger."shub_loan_move" (organization_id, "loan");
CREATE INDEX ON shub_ledger."shub_loan_move" (organization_id, "part");
CREATE UNIQUE INDEX ON shub_ledger."shub_loan_move" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_loan_move" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_loan_move" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_loan_move" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_member_application" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "tax" varchar(16) NOT NULL,
    "name" varchar(50) NOT NULL,
    "category" varchar(50) NOT NULL,
    "received" date NOT NULL,
    "source" varchar(200) NOT NULL,
    "status" varchar(12) NOT NULL DEFAULT 'pending',
    "decision" date,
    "ref" varchar(200),
    "reason" varchar(500),
    "notified" date,
    "notice_ref" varchar(200),
    "appeal" date,
    "appeal_ref" varchar(200),
    "appeal_decision" date,
    "appeal_outcome" varchar(12),
    "appeal_decision_ref" varchar(200),
    "appeal_reason" varchar(500),
    "member_id" integer,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."shub_member_application" (organization_id, "member_id");
CREATE INDEX ON shub_ledger."shub_member_application" (organization_id, "tax", "status");
ALTER TABLE shub_ledger."shub_member_application" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_member_application" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_member_application" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_member_term" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "member_id" integer NOT NULL,
    "starts" date NOT NULL,
    "category" varchar(50) NOT NULL,
    "admission_ref" varchar(200) NOT NULL,
    "ends" date,
    "exit_kind" varchar(12),
    "exit_ref" varchar(200),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_member_term" (organization_id, "member_id", "starts");
ALTER TABLE shub_ledger."shub_member_term" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_member_term" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_member_term" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_nature_posting" (
    "gift" varchar(36) NOT NULL,
    "entry" integer NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "debit" integer NOT NULL,
    "credit" integer NOT NULL,
    "posted" date NOT NULL,
    "reversal" integer,
    PRIMARY KEY (organization_id, "gift"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_nature_posting" (organization_id, "entry");
CREATE UNIQUE INDEX ON shub_ledger."shub_nature_posting" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_nature_posting" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_nature_posting" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_nature_posting" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_order_billing" (
    "order_id" integer NOT NULL,
    "line_id" integer NOT NULL,
    "invoice" integer NOT NULL,
    "quantity" decimal(12,2) NOT NULL,
    PRIMARY KEY (organization_id, "line_id", "invoice"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."shub_order_billing" (organization_id, "order_id", "invoice");
ALTER TABLE shub_ledger."shub_order_billing" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_order_billing" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_order_billing" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_quote" (
    "quote_id" integer NOT NULL,
    "invoice" integer,
    "cancelled" smallint NOT NULL DEFAULT 0,
    "order_id" integer,
    PRIMARY KEY (organization_id, "quote_id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_quote" (organization_id, "invoice");
CREATE UNIQUE INDEX ON shub_ledger."shub_quote" (organization_id, "order_id");
ALTER TABLE shub_ledger."shub_quote" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_quote" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_quote" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_requests" (
    "token" varchar(36) NOT NULL,
    "digest" varchar(64) NOT NULL,
    "result" text NOT NULL,
    PRIMARY KEY (organization_id, "token"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
ALTER TABLE shub_ledger."shub_requests" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_requests" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_requests" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_soci" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "person_id" integer NOT NULL,
    "category" varchar(50) NOT NULL,
    "admitted" date NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_soci" (organization_id, "person_id");
ALTER TABLE shub_ledger."shub_soci" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_soci" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_soci" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_staff_batch" (
    "id" varchar(36) NOT NULL,
    "period" date NOT NULL,
    "reference" varchar(100) NOT NULL,
    "posted" date NOT NULL,
    "snapshot" jsonb NOT NULL,
    "entry_id" integer NOT NULL,
    "reversal" integer,
    "reversed_on" date,
    "reason" varchar(160),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_staff_batch" (organization_id, "entry_id");
CREATE UNIQUE INDEX ON shub_ledger."shub_staff_batch" (organization_id, "period", "reference");
CREATE UNIQUE INDEX ON shub_ledger."shub_staff_batch" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_staff_batch" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_staff_batch" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_staff_batch" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_staff_due" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "batch" varchar(36) NOT NULL,
    "name" varchar(100) NOT NULL,
    "tax_code" varchar(16) NOT NULL,
    "kind" varchar(8) NOT NULL,
    "area" varchar(1) NOT NULL,
    "account" integer NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "due" date NOT NULL,
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_staff_due" (organization_id, "batch", "tax_code", "kind");
ALTER TABLE shub_ledger."shub_staff_due" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_staff_due" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_staff_due" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_staff_payment" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "due_id" integer NOT NULL,
    "posted" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "reference" varchar(160) NOT NULL,
    "entry_id" integer NOT NULL,
    "reversal" integer,
    "reversed_on" date,
    "reason" varchar(160),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."shub_staff_payment" (organization_id, "due_id");
CREATE UNIQUE INDEX ON shub_ledger."shub_staff_payment" (organization_id, "entry_id");
CREATE UNIQUE INDEX ON shub_ledger."shub_staff_payment" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_staff_payment" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_staff_payment" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_staff_payment" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_volunteer_claim" (
    "id" varchar(36) NOT NULL,
    "volunteer" varchar(36) NOT NULL,
    "label" varchar(200) NOT NULL,
    "approved" date NOT NULL,
    "due" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "cost" integer NOT NULL,
    "debt" integer NOT NULL,
    "area" varchar(1) NOT NULL,
    "entry_id" integer NOT NULL,
    "reversal" integer,
    "reversed_on" date,
    "reason" varchar(160),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX ON shub_ledger."shub_volunteer_claim" (organization_id, "entry_id");
CREATE UNIQUE INDEX ON shub_ledger."shub_volunteer_claim" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_volunteer_claim" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_volunteer_claim" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_volunteer_claim" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_volunteer_evidence" (
    "claim" varchar(36) NOT NULL,
    "digest" varchar(64) NOT NULL,
    PRIMARY KEY (organization_id, "claim", "digest"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."shub_volunteer_evidence" (organization_id, "digest");
ALTER TABLE shub_ledger."shub_volunteer_evidence" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_volunteer_evidence" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_volunteer_evidence" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

CREATE TABLE shub_ledger."shub_volunteer_move" (
    "id" integer GENERATED BY DEFAULT AS IDENTITY,
    "volunteer" varchar(36) NOT NULL,
    "claim" varchar(36),
    "advance_id" integer,
    "kind" varchar(12) NOT NULL,
    "posted" date NOT NULL,
    "amount" decimal(11,2) NOT NULL,
    "asset" integer,
    "treasury" integer,
    "area" varchar(1) NOT NULL,
    "reference_text" varchar(160) NOT NULL,
    "entry_id" integer NOT NULL,
    "reversal" integer,
    "reversed_on" date,
    "reason" varchar(160),
    PRIMARY KEY (organization_id, "id"),
    organization_id uuid NOT NULL DEFAULT shub_ledger.organization() REFERENCES public.core_organization(id) ON DELETE RESTRICT
);
CREATE INDEX ON shub_ledger."shub_volunteer_move" (organization_id, "advance_id");
CREATE INDEX ON shub_ledger."shub_volunteer_move" (organization_id, "claim");
CREATE UNIQUE INDEX ON shub_ledger."shub_volunteer_move" (organization_id, "entry_id");
CREATE UNIQUE INDEX ON shub_ledger."shub_volunteer_move" (organization_id, "reversal");
ALTER TABLE shub_ledger."shub_volunteer_move" ENABLE ROW LEVEL SECURITY;
ALTER TABLE shub_ledger."shub_volunteer_move" FORCE ROW LEVEL SECURITY;
CREATE POLICY organization_rows ON shub_ledger."shub_volunteer_move" USING (organization_id = shub_ledger.organization()) WITH CHECK (organization_id = shub_ledger.organization());

ALTER TABLE shub_ledger."shub_award_change" ADD FOREIGN KEY (organization_id, "award") REFERENCES shub_ledger."shub_award" (organization_id, "id");
ALTER TABLE shub_ledger."shub_award_cost" ADD FOREIGN KEY (organization_id, "award") REFERENCES shub_ledger."shub_award" (organization_id, "id");
ALTER TABLE shub_ledger."shub_award_part" ADD FOREIGN KEY (organization_id, "award") REFERENCES shub_ledger."shub_award" (organization_id, "id");
ALTER TABLE shub_ledger."shub_award_payment" ADD FOREIGN KEY (organization_id, "part") REFERENCES shub_ledger."shub_award_part" (organization_id, "id");
ALTER TABLE shub_ledger."shub_award_return" ADD FOREIGN KEY (organization_id, "award") REFERENCES shub_ledger."shub_award" (organization_id, "id");
ALTER TABLE shub_ledger."shub_booking" ADD FOREIGN KEY (organization_id, "activity") REFERENCES shub_ledger."shub_activity" (organization_id, "id");
ALTER TABLE shub_ledger."shub_booking_refund" ADD FOREIGN KEY (organization_id, "booking") REFERENCES shub_ledger."shub_booking" (organization_id, "id");
ALTER TABLE shub_ledger."shub_fee" ADD FOREIGN KEY (organization_id, "member_id") REFERENCES shub_ledger."shub_soci" (organization_id, "id");
ALTER TABLE shub_ledger."shub_fee" ADD FOREIGN KEY (organization_id, "plan_id") REFERENCES shub_ledger."shub_fee_plan" (organization_id, "id");
ALTER TABLE shub_ledger."shub_fee_receipt" ADD FOREIGN KEY (organization_id, "fee_id") REFERENCES shub_ledger."shub_fee" (organization_id, "id");
ALTER TABLE shub_ledger."shub_gift" ADD FOREIGN KEY (organization_id, "purpose_id") REFERENCES shub_ledger."shub_gift_purpose" (organization_id, "id");
ALTER TABLE shub_ledger."shub_loan_due" ADD FOREIGN KEY (organization_id, "loan") REFERENCES shub_ledger."shub_loan" (organization_id, "id");
ALTER TABLE shub_ledger."shub_loan_move" ADD FOREIGN KEY (organization_id, "loan") REFERENCES shub_ledger."shub_loan" (organization_id, "id");
ALTER TABLE shub_ledger."shub_loan_move" ADD FOREIGN KEY (organization_id, "part") REFERENCES shub_ledger."shub_loan_due" (organization_id, "id");
ALTER TABLE shub_ledger."shub_member_application" ADD FOREIGN KEY (organization_id, "member_id") REFERENCES shub_ledger."shub_soci" (organization_id, "id");
ALTER TABLE shub_ledger."shub_member_term" ADD FOREIGN KEY (organization_id, "member_id") REFERENCES shub_ledger."shub_soci" (organization_id, "id");
ALTER TABLE shub_ledger."shub_staff_due" ADD FOREIGN KEY (organization_id, "batch") REFERENCES shub_ledger."shub_staff_batch" (organization_id, "id");
ALTER TABLE shub_ledger."shub_staff_payment" ADD FOREIGN KEY (organization_id, "due_id") REFERENCES shub_ledger."shub_staff_due" (organization_id, "id");
ALTER TABLE shub_ledger."shub_volunteer_evidence" ADD FOREIGN KEY (organization_id, "claim") REFERENCES shub_ledger."shub_volunteer_claim" (organization_id, "id");
ALTER TABLE shub_ledger."shub_volunteer_move" ADD FOREIGN KEY (organization_id, "claim") REFERENCES shub_ledger."shub_volunteer_claim" (organization_id, "id");
ALTER TABLE shub_ledger."shub_volunteer_move" ADD FOREIGN KEY (organization_id, "advance_id") REFERENCES shub_ledger."shub_volunteer_move" (organization_id, "id");
