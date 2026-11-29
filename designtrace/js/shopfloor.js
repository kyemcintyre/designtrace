/* Copyright (C) 2026		Kye McIntyre
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/*
 * Shop floor page: the % complete and failure reason only show when a run did not fully work,
 * and a failed run has no good parts. Without JavaScript every field stays visible.
 */
document.addEventListener('DOMContentLoaded', function () {
	var form = document.getElementById('sf-attempt');
	if (!form) {
		return;
	}
	var notOk = form.querySelector('.sf-notok');
	var good = form.querySelector('input[name="qty_good"]');
	var goodDefault = good ? good.value : '';
	var update = function () {
		var checked = form.querySelector('input[name="result"]:checked');
		var value = checked ? checked.value : '1';
		if (notOk) {
			notOk.style.display = (value === '1') ? 'none' : '';
		}
		if (good) {
			good.disabled = (value === '2');
			if (value !== '2' && good.value === '') {
				good.value = goodDefault;
			}
		}
	};
	form.querySelectorAll('input[name="result"]').forEach(function (input) {
		input.addEventListener('change', update);
	});
	update();
});
