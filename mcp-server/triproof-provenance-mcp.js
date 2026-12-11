#!/usr/bin/env node
'use strict';

const { startDomainServer } = require('./domain-server');

startDomainServer({
  name: 'triproof-provenance-mcp',
  allowedTools: [
    'verify_serial',
    'product_passport',
    'batch_quota',
    'serial_gap_analysis',
  ],
});
