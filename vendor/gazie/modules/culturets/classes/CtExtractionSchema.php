<?php
/*
 * CulturaETS — versioned JSON Schemas for structured extraction per document type.
 * Each schema carries a version; changing a schema bumps its version. Schemas are used
 * both to drive Ollama structured output and to validate the returned JSON.
 */

class CtExtractionSchema
{
    /**
     * @return array<string,array{version:int,schema:array}>
     */
    private static function all()
    {
        return array(
            'STATUTO' => array('version' => 1, 'schema' => array(
                'type' => 'object',
                'properties' => array(
                    'denominazione' => array('type' => 'string'),
                    'sede' => array('type' => 'string'),
                    'scopo' => array('type' => 'string'),
                    'data_costituzione' => array('type' => 'string'),
                ),
            )),
            'ATTRIBUZIONE_CF_PIVA' => array('version' => 1, 'schema' => array(
                'type' => 'object',
                'properties' => array(
                    'codice_fiscale' => array('type' => 'string'),
                    'partita_iva' => array('type' => 'string'),
                    'data' => array('type' => 'string'),
                ),
                'required' => array('codice_fiscale'),
            )),
            'RUNTS_PROVVEDIMENTO' => array('version' => 1, 'schema' => array(
                'type' => 'object',
                'properties' => array(
                    'numero_repertorio' => array('type' => 'string'),
                    'sezione' => array('type' => 'string'),
                    'data_iscrizione' => array('type' => 'string'),
                    'ufficio' => array('type' => 'string'),
                ),
            )),
            'VISURA_CAMERALE' => array('version' => 1, 'schema' => array(
                'type' => 'object',
                'properties' => array(
                    'denominazione' => array('type' => 'string'),
                    'rea' => array('type' => 'string'),
                    'codice_fiscale' => array('type' => 'string'),
                    'natura_giuridica' => array('type' => 'string'),
                    'sede' => array('type' => 'string'),
                    'data' => array('type' => 'string'),
                ),
            )),
            'VERBALE' => array('version' => 1, 'schema' => array(
                'type' => 'object',
                'properties' => array(
                    'tipo_assemblea' => array('type' => 'string', 'enum' => array('ordinaria', 'straordinaria')),
                    'data' => array('type' => 'string'),
                    'oggetto' => array('type' => 'string'),
                ),
            )),
            'BILANCIO' => array('version' => 1, 'schema' => array(
                'type' => 'object',
                'properties' => array(
                    'esercizio' => array('type' => 'number'),
                    'totale_proventi' => array('type' => 'number'),
                    'totale_oneri' => array('type' => 'number'),
                ),
            )),
        );
    }

    /**
     * @param  string $type
     * @return array{version:int,schema:array}|null
     */
    public static function forType($type)
    {
        $all = self::all();
        return isset($all[$type]) ? $all[$type] : null;
    }
}
