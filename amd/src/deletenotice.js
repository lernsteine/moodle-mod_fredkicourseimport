// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Adds a FredKI notice to the "Delete activity" dialogue of the course page.
 *
 * Moodle's dialogue cannot be extended by plugins, so the notice is added to it when it opens
 * for a FredKI course data activity (alone or in a bulk selection).
 *
 * @module     mod_fredkicourseimport/deletenotice
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getCurrentCourseEditor} from 'core_courseformat/courseeditor';

const NOTICECLASS = 'fredki-delete-notice';

/**
 * Ids of the activities the clicked delete action is about.
 *
 * @param {HTMLElement} target the clicked element
 * @returns {string[]}
 */
const targetIds = (target) => {
    const ids = [];
    if (target.dataset.id) {
        ids.push(String(target.dataset.id));
    }
    if (target.dataset.bulk) {
        try {
            const bulk = getCurrentCourseEditor().get('bulk');
            if (bulk && bulk.enabled && bulk.selectedType === target.dataset.bulk) {
                bulk.selection.forEach((id) => ids.push(String(id)));
            }
        } catch (e) {
            // No course editor: only the clicked activity counts.
        }
    }
    return ids;
};

/**
 * Adds the notice to a delete dialogue opened after the click (the body is rendered asynchronously).
 *
 * @param {string} html the notice
 * @param {Set<Element>} before dialogues that were already there before the click
 */
const addToDialogue = (html, before) => {
    const started = Date.now();
    const timer = setInterval(() => {
        if (Date.now() - started > 5000) {
            clearInterval(timer);
            return;
        }
        document.querySelectorAll('.modal').forEach((modal) => {
            if (before.has(modal) || !modal.querySelector('[data-action="delete"]')) {
                return;
            }
            const body = modal.querySelector('.modal-body');
            if (!body || body.textContent.trim() === '' || body.querySelector('.' + NOTICECLASS)) {
                return;
            }
            const notice = document.createElement('div');
            notice.className = 'alert alert-warning mt-3 mb-0 ' + NOTICECLASS;
            notice.innerHTML = html;
            body.appendChild(notice);
        });
    }, 100);
};

/**
 * Watches the delete actions of the course page.
 *
 * @param {Object} notices notice per course module id of a FredKI course data activity
 * @param {string} bulknotice notice for a selection of several activities
 */
export const init = (notices, bulknotice) => {
    if (document.body.dataset.fredkiDeleteNotice === '1') {
        return;
    }
    document.body.dataset.fredkiDeleteNotice = '1';
    document.addEventListener('click', (event) => {
        const target = event.target.closest('[data-action="cmDelete"]');
        if (!target) {
            return;
        }
        const ids = targetIds(target).filter((id) => notices[id] !== undefined);
        if (!ids.length) {
            return;
        }
        const many = targetIds(target).length > 1;
        const before = new Set(document.querySelectorAll('.modal'));
        addToDialogue(many ? bulknotice : notices[ids[0]], before);
    }, true);
};

/**
 * Adds the notice to the confirmation box of a page ("Delete course", old "Delete activity" page).
 *
 * @param {string} html the notice
 */
export const confirmpage = (html) => {
    if (document.querySelector('.' + NOTICECLASS)) {
        return;
    }
    const notice = document.createElement('div');
    notice.className = 'alert alert-warning mt-3 mb-0 ' + NOTICECLASS;
    notice.innerHTML = html;
    const body = document.querySelector('#notice .modal-body') || document.querySelector('#region-main');
    if (!body) {
        return;
    }
    if (body.classList.contains('modal-body')) {
        body.appendChild(notice);
    } else {
        notice.classList.replace('mt-3', 'mb-3');
        body.prepend(notice);
    }
};
