#!/usr/bin/env node
'use strict';

const { startDomainServer } = require('./domain-server');

startDomainServer({
  name: 'triproof-factory-iot-mcp',
  allowedTools: [
    'factory_qc_scans',
    'label_pairing_audit',
    'iot_station_status',
  ],
});
