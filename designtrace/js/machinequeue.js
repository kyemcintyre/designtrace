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
 * Machine queue board: drag a card within a column to reorder that machine's queue, or into another column to move the
 * step to that machine. Each drop saves the order of the column it landed in. The arrow buttons do the same without
 * JavaScript (and on touch screens, where drag and drop does not work).
 */
document.addEventListener('DOMContentLoaded', function () {
	var board = document.getElementById('dt-board');
	if (!board || board.getAttribute('data-canmove') !== '1') {
		return;
	}
	var dragged = null;
	var origin = null;	// Where the dragged card was, to put it back when it is not dropped on a column
	var dropped = false;

	// Card the dragged one goes before, from the pointer's height
	var cardAfter = function (list, y) {
		var cards = Array.prototype.slice.call(list.querySelectorAll('.dt-card[draggable="true"]:not(.dt-dragging)'));
		for (var i = 0; i < cards.length; i++) {
			var box = cards[i].getBoundingClientRect();
			if (y < box.top + box.height / 2) {
				return cards[i];
			}
		}
		return null;
	};

	var save = function (list) {
		var body = new URLSearchParams();
		body.append('token', board.getAttribute('data-token'));
		body.append('action', 'reorder');
		body.append('ajax', '1');
		body.append('target', list.getAttribute('data-resource'));
		list.querySelectorAll('.dt-card[draggable="true"]').forEach(function (card) {
			body.append('steps[]', card.getAttribute('data-step'));
		});
		fetch(board.getAttribute('data-url'), {method: 'POST', body: body, credentials: 'same-origin'})
			.then(function (r) {
				return r.json();
			})
			.then(function (data) {
				if (!data.ok) {
					window.alert(data.error || board.getAttribute('data-error'));
				}
				window.location.reload();
			})
			.catch(function () {
				window.alert(board.getAttribute('data-error'));
				window.location.reload();
			});
	};

	board.addEventListener('dragstart', function (e) {
		var card = e.target.closest ? e.target.closest('.dt-card[draggable="true"]') : null;
		if (!card) {
			return;
		}
		dragged = card;
		origin = {parent: card.parentNode, next: card.nextSibling};
		dropped = false;
		card.classList.add('dt-dragging');
		e.dataTransfer.effectAllowed = 'move';
		e.dataTransfer.setData('text/plain', card.getAttribute('data-step'));
	});
	board.addEventListener('dragend', function () {
		if (dragged) {
			dragged.classList.remove('dt-dragging');
			if (!dropped && origin) {
				// Dropped outside a column or cancelled (Esc): nothing is saved, so the card goes back
				origin.parent.insertBefore(dragged, origin.next);
			}
		}
		dragged = null;
		origin = null;
	});
	board.querySelectorAll('.dt-list').forEach(function (list) {
		list.addEventListener('dragover', function (e) {
			if (!dragged) {
				return;
			}
			e.preventDefault();
			var empty = list.querySelector('.dt-empty');
			if (empty) {
				empty.remove();
			}
			var after = cardAfter(list, e.clientY);
			if (after) {
				list.insertBefore(dragged, after);
			} else {
				list.appendChild(dragged);
			}
		});
		list.addEventListener('drop', function (e) {
			if (!dragged) {
				return;
			}
			e.preventDefault();
			dropped = true;
			save(list);
		});
	});
});
