<?php
declare(strict_types=1);

/**
 * Fachada confiável do Oracle Comportamental F05 (rumo10-discipline-f05-v1).
 *
 * Delega integralmente a execução ao supervisor isolado (f05-oracle-supervisor.php),
 * que nunca carrega o runtime candidato no próprio processo (P1-02).
 */

require __DIR__ . '/f05-oracle-supervisor.php';
