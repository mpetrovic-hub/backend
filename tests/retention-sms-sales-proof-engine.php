<?php

// Shares the real-engine fixture, but targets the public original-lookup boundary for cache fencing.
$deletions = new Kiwi_Retention_Sms_Deletion_Evidence($f['runs']);
$reader = new Kiwi_Retention_Archive_Reader($f['archive'], $f['lock']);
$lookup = new Kiwi_Sms_Body_Variant_Service($f['config'], new Kiwi_Sms_Body_Variant_Repository(), $reader, $deletions);
$lease = $f['runs']->acquire_source_creation_lock($f['key']);
$guard = static fn():bool => $f['runs']->owns_source_creation_lock($f['key'], $lease);
$deletions->begin_read_scope($guard);
$before = $wpdb->sms_history_reads;
for($i=1;$i<=3;$i++) { et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal'.$i)['status']==='found',
    'Protected original lookup still verifies the exact archived row '.$i); }
et_check($wpdb->sms_history_reads-$before===1, 'Unchanged protected basis runs the global deletion-history walk only once');
$saved = $f['runs']->find_run_by_id($historical);
$changed = json_decode($saved['gate_results_json'],true);$changed['deleted_batches'][0]['ids'][]=999;
$wpdb->update($f['runs']->get_table_name(),['deleted_rows'=>9,'gate_results_json'=>json_encode($changed)],['id'=>$historical]);
et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal1')['status']==='read_error',
    'A changed historical token outside the requested ID invalidates a positive completeness proof');
$wpdb->update($f['runs']->get_table_name(),['deleted_rows'=>8,'gate_results_json'=>$saved['gate_results_json']],['id'=>$historical]);
et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal1')['status']==='found', 'Restored exact evidence is verified anew');
$held = $f['lock']->acquire_for_archive($path);
$sqlite = new PDO('sqlite:'.$path);$sqlite->exec('DELETE FROM "'.$source['source_table'].'" WHERE id=8');$sqlite=null;
$f['lock']->release($held['handle']);
et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal1')['status']==='read_error',
    'A changed archive basis with a lost different original cannot reuse completeness or falsely identify this code');
$held = $f['lock']->acquire_for_archive($path);
$f['archive']->archive_snapshot_batch($source, [$old[7]], '2026-02-01 00:00:00', 'sales-history', $path);
$f['lock']->release($held['handle']);
et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal1')['status']==='found', 'A repaired local fixture is checked before reuse');
$f['runs']->release_source_creation_lock($lease);
et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal1')['status']==='read_error', 'Lost source ownership never reuses a positive proof');
$lease = $f['runs']->acquire_source_creation_lock($f['key']);
et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal1')['status']==='read_error', 'An observed lost lease poisons its old read scope even after reacquisition');
$deletions->end_read_scope();$deletions->begin_read_scope($guard);
et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal1')['status']==='found', 'A fresh guarded scope verifies the new lease');
$oldConnection=$wpdb->pdo;$f['runs']->release_source_creation_lock($lease);
$wpdb->pdo=et_connection($settings,$database);$lease=$f['runs']->acquire_source_creation_lock($f['key']);
et_check($lookup->resolve_assignment_from_visible_token('SalesOriginal1')['status']==='read_error', 'A new connection holding the same named lock cannot inherit the old proof');
$deletions->end_read_scope();$f['runs']->release_source_creation_lock($lease);$wpdb->pdo=$oldConnection;
$before=$wpdb->sms_history_reads;
et_check($lookup->resolve_assignment_from_visible_token('CurrentSales9')['source']==='mysql'
    && $wpdb->sms_history_reads===$before, 'MySQL-first hits perform no archive completeness work');
