<?php

namespace Barn2\Plugin\Document_Library\Dependencies\Lib\Usage;

/**
 * Contract a plugin implements to say what usage data it reports.
 *
 * The lib never knows what a plugin collects. It only asks for the schema, asks for the values, and
 * sends what passes the schema. See Snapshot_Schema for the field types.
 *
 * @package   Barn2\barn2-lib
 * @author    Barn2 Plugins <support@barn2.com>
 * @license   GPL-3.0
 * @copyright Barn2 Media Ltd
 */
interface Snapshot_Collector
{
    /**
     * The fields this plugin reports: [ 'field_name' => [ 'type' => ..., 'label' => '...' ], ... ].
     *
     * Used to filter the payload before it is sent, and as the single source for the privacy text and
     * the data dictionary.
     *
     * @return array
     */
    public function schema() : array;
    /**
     * The current values, keyed by field name. Aggregate counts, flags and fixed choices only.
     * Throw or return null to skip this attempt; it will be retried.
     *
     * @return array|null
     */
    public function collect() : ?array;
}
