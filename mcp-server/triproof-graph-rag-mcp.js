#!/usr/bin/env node
'use strict';

const { startDomainServer } = require('./domain-server');

startDomainServer({
  name: 'triproof-graph-rag-mcp',
  allowedTools: [
    'recall_blast_radius',
    'clone_cluster_subgraph',
    'retrieve_contextual_rag',
    'retrieve_sop_gs1_compliance',
    'trace_rework_lineage',
  ],
});
