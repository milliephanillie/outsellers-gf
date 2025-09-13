<?php
// Modal + overlay only on the Bulk Subscription page (no GF coupling)
add_action('wp_footer', function () {
  $regions = get_posts([
    'post_type'   => 'region',
    'post_status' => 'publish',
    'numberposts' => -1,
    'orderby'     => 'title',
    'order'       => 'ASC',
  ]);

  if (!$regions) return; ?>

  <div id="locations-popup" class="otslr-modal" role="dialog" aria-modal="true" aria-labelledby="otslr-location-heading" hidden>
    <div class="otslr-modal__content">
      <button type="button" class="otslr-modal__close" data-close aria-label="<?php echo esc_attr__('Close', 'otslr'); ?>">×</button>
      <h2 id="otslr-location-heading" class="otslr-modal__title">Choose Location</h2>

      <div class="otslr-see-all-locations">
        <?php foreach ($regions as $region):
          $terms = wp_get_post_terms($region->ID, 'zip-codes');
          if (is_wp_error($terms) || empty($terms)) continue; ?>
          <section class="otslr-region">
            <h3 class="otslr-region__title"><?php echo esc_html(get_the_title($region)); ?></h3>
            <ul class="otslr-region__list">
              <?php foreach ($terms as $term): ?>
                <li class="otslr-region__item"><a class="otslr-zip-trigger" data-value="<?php echo esc_html($term->name); ?>" href="#"><?php echo esc_html($term->name); ?></a></li>
              <?php endforeach; ?>
            </ul>
          </section>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="otslr-bg-overlay" data-close hidden></div>

  <style>
	  .otslr-bg-overlay{position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9998}
	  .otslr-modal{position:fixed;inset:0;display:flex;align-items:center;justify-content:center;z-index:9999}
	  .otslr-modal[hidden],.otslr-bg-overlay[hidden]{display:none!important}
	  .otslr-modal__content{position:relative;max-width:900px;width:90vw;max-height:80vh;overflow:auto;background:#fff;border-radius:12px;padding:24px;box-shadow:0 24px 48px rgba(0,0,0,.25)}
	  .otslr-modal__close{position:absolute;top:10px;right:12px;background:transparent;border:0;font-size:28px;line-height:1;cursor:pointer}
	  .otslr-modal__title{margin:0 0 12px;font-size:22px;line-height:1.3}
	  .otslr-see-all-locations{display:block}
	  .otslr-region{margin:0 0 16px}
	  .otslr-region__title{margin:0 0 8px}
	  .otslr-region__list{margin:0;padding-left:18px;list-style:disc;display:flex;flex-wrap:wrap;gap:8px 16px; list-style: none;}
	  .otslr-region__item{margin:0}
	  body.otslr-modal-open{overflow:hidden}
	  .otslr-region__item a {
		  margin: 0;
		  background: rgba(0,0,0,.25);
		  padding: 14px 21px;
		  border-radius: 7px;
		  font-size: 14px;
		  line-height: 14px;
		  transition: .3s all ease;
		  display: flex;
		  align-items: center;
		  text-align: center;
		  justify-content: center;
	  }
	  
	  .otslr-region__item a:hover {
		  margin: 0;
		  background: #d9d9d9;
		  padding: 14px 21px;
		  border-radius: 7px;
		  font-size: 14px;
		  line-height: 14px;
			transition: .3s all ease;
	  }
  </style>

<script>
(function () {
  if (window.otslrModalInit) return; window.otslrModalInit = true;

  var modal = document.getElementById('locations-popup');
  var overlay = document.querySelector('.otslr-bg-overlay');
  if (!modal || !overlay) return;

  function openModal(e) {
    if (e) e.preventDefault();
    modal.hidden = false;
    overlay.hidden = false;
    document.body.classList.add('otslr-modal-open');
    var closeBtn = modal.querySelector('[data-close]');
    if (closeBtn) closeBtn.focus();
  }

  function closeModal(e) {
    if (e) e.preventDefault();
    modal.hidden = true;
    overlay.hidden = true;
    document.body.classList.remove('otslr-modal-open');
  }

  document.addEventListener('click', function (e) {
    var openTrigger = e.target.closest('.otslr-modal-trigger, [aria-controls="locations-popup"]');
    if (openTrigger) {
      openModal(e);
      return;
    }

    if (e.target.closest('[data-close], .otslr-modal__close, .otslr-bg-overlay')) {
      closeModal(e);
      return;
    }

    var zip = e.target.closest('.otslr-zip-trigger');
    if (zip && zip.closest('#locations-popup')) {
      e.preventDefault();
      var input = document.querySelector('.otslr-special-input');
      if (input) {
        var val = zip.getAttribute('data-value') || '';
        input.value = val;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
      }
      closeModal();
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !modal.hidden) closeModal(e);
  });
})();
</script>

<?php });
