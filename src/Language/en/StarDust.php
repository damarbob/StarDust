<?php

return [
    'concurrencyModelLostUpdate' => 'Concurrency Conflict: Model {id} has been modified by another process. Client version: {client}, Server version: {server}. Please refresh and try again.',
    'concurrencyEntryLostUpdate' => 'Concurrency Conflict: Entry {id} has been modified by another process. Client version: {client}, Server version: {server}. Please refresh and try again.',
    'unsupportedFilterOperator'  => 'Unsupported filter operator "{operator}". Allowed operators: =, !=, >, >=, <, <=, LIKE.',
    'unsupportedColumnName'      => 'A filter or sort field name may not contain two or more colons or a null byte.',
    'unsupportedFieldName'       => 'A search field name must be valid UTF-8.',
];
