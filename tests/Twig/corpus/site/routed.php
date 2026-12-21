<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='Routed' clonable='1' routable='1'>
    <cms:route name='list' path='' />
    <cms:route name='item' path='item/{:id}'>
        <cms:route_constraints id='([0-9]+)' />
    </cms:route>
    <cms:route name='named' path='by-name/{:slug}' />
</cms:template>
ROUTED
<?php COUCH::invoke(); ?>
