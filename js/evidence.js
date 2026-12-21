var show_expand = false;
var show_expand_latest = true;


$(function() {

	// used in host.php
	$('#evidence_info').click(function(event) {

		event.preventDefault();
		$.get(urlPath+'plugins/evidence/evidence.php?host_id='+$('#evidence_info').data('evidence_id'))
			.done(function(data) {
			$('#ping_results').html(data);
			hostInfoHeight = $('.hostInfoHeader').height();
		})
		.fail(function(data) {
			getPresentHTTPError(data);
		});
	})

	// in tab
	$('#clear').unbind().on('click', function() {
		clearFilter();
	});

	$('#filter').unbind().on('change', function() {
		applyFilter();
	});

	$('#form_evidence').unbind().on('submit', function(event) {
		event.preventDefault();
		applyFilter();
	});

	// open date
	$('dd').hide();
	$('dt').click(function () {
        	$(this).next('dd').slideToggle(250);
	});

	// expand/hide all dates
	$('#ch_expand').off('click').on('click', function() {
		if (show_expand) {
			show_expand = false;
			$('dd').hide();
		} else {
			show_expand = true;
			$('dd').slideToggle(250);
		}
	});

	// expand/hide latest date
	$('#ch_expand_latest').off('click').on('click', function() {
			$('.latest').click();
	});

	// display/hide paragraphs; the preference is saved with a POST so it carries the CSRF token
	$('input[data-evidence-section]').off('click').on('click', function() {
		var what = this.id.replace(/^ch_/, '');
		var paragraph = $('.paragraph_' + what);
		var show = paragraph.css('display') != 'block';

		paragraph.css('display', show ? 'block' : 'none');

		$.post(urlPath + 'plugins/evidence/evidence_tab.php', {
			__csrf_magic: csrfMagicToken,
			action: 'setting',
			what: what,
			state: show
		});
	});
});


// used in evidence_tab.php
function applyFilter() {
	let strURL = 'evidence_tab.php' +
		'?host_id=' + $('#host_id').val() +
		'&template_id=' + $('#template_id').val() +
		'&scan_date=' + $('#scan_date').val() +
		'&find_text=' + $('#find_text').val() +
		'&header=false&action=find';
	loadPageNoHeader(strURL);
}

function clearFilter() {
	let strURL = 'evidence_tab.php?clear=1&header=false';
	loadPageNoHeader(strURL);
}
