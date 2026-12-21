<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='Products' clonable='1'>
    <cms:editable name='pp_price' type='text' validator='non_negative_decimal' />
    <cms:editable name='pp_options' type='textarea' />
    <cms:editable name='pp_requires_shipping' type='radio' opt_values='No=0 | Yes=1' />
</cms:template>
PRODUCT <cms:show k_page_name />
<?php COUCH::invoke(); ?>
