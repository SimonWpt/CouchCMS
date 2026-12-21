<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='Nested' clonable='1' nested_pages='1'>
    <cms:editable name='note' type='text' />
</cms:template>
NESTED <cms:show k_page_name />
<?php COUCH::invoke(); ?>
