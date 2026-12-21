<?php require_once( 'couch/cms.php' ); ?>
  <cms:template title='Laden' order='50' clonable='1'/>
  <cms:embed value='cs/be/shop.html'/><!DOCTYPE html>
  <html lang="de">
  <cms:embed value='cs/fe/head.html'/>
  <body>
  <cms:embed value='cs/func/header.html'/>
  <cms:call value='header' title='Der Laden'/>

  <cms:if k_is_page>
    <cms:embed value='cs/fe/detail.html'/>
  </cms:if>

  <cms:if k_is_list || k_is_folder>
    <cms:embed value='cs/fe/list.html'/>
  </cms:if>

  <cms:embed 'cs/fe/footer.html' />
  </body>
  </html>
<?php COUCH::invoke(); ?>
