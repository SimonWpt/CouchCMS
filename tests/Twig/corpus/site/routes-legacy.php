<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='Routes' clonable='1' routable='1'>
    <cms:route name='list' path='' />
    <cms:route name='item' path='item/{:id}'>
        <cms:route_constraints id='([0-9]+)' />
    </cms:route>
    <cms:route name='named' path='by-name/{:slug}/{:mode}'>
        <cms:route_values mode='kurz' />
        <cms:route_validators slug='min_len=2' />
    </cms:route>
</cms:template>
<cms:match_route is_404='0' />ROUTE=[<cms:show k_matched_route />] ID=[<cms:show rt_id />] SLUG=[<cms:show rt_slug />/<cms:show rt_mode />]
LINKS=[<cms:route_link 'item' rt_id='5' />|<cms:route_link 'named' rt_slug='abc' rt_mode='lang' />|<cms:route_link 'list' />]
<?php COUCH::invoke(); ?>
