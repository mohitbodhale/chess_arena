653:         rematchBtn.addEventListener('click', function () {
654:             el.matchEndModal.classList.remove('is-open');
655:             // Auto-redirect to user contest page after match ends
656:             window.location.href = '/my-contests';
657:         });