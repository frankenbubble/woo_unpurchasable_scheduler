<?php
// Helper for tests/realtime.sh: schedule a 1-minute window starting at the
// next-but-one minute boundary for category ww-a. Prints "pid url start end".
require __DIR__ . '/bootstrap.php';
ww_reset();
$fx = ww_fixtures();
ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
update_post_meta( $fx['simple_a'], '_spp_purchasable_status', 'no' );
$start = ( intdiv( time(), 60 ) + 2 ) * 60;
$end   = $start + 60;
ww_save_settings( $start, $end, array( $fx['cat_a'] ) );
do_action( 'litespeed_purge_all' );
\LiteSpeed\Core::kick_purge_queue();
echo $fx['simple_a'], ' ', get_permalink( $fx['simple_a'] ), ' ', $start, ' ', $end, "\n";
