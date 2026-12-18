<script nonce="{{ $cspNonce }}">
    window.dmsNumber = (() => {
        const numberFormat = @js(['decimal' => __('dms.locale.format.decimal'), 'thousands' => __('dms.locale.format.thousands')]);
        const escaped = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const grouped = new RegExp('^-?\\d{1,3}(' + escaped(numberFormat.thousands) + '\\d{3})+(' + escaped(numberFormat.decimal) + '\\d+)?$');
        return {
            format: numberFormat,
            number(raw) {
                let text = String(raw ?? '').trim().replace(/[\s\u00a0\u202f']/g, '');
                if (numberFormat.decimal === ',') {
                    const comma = text.lastIndexOf(','), dot = text.lastIndexOf('.');
                    if (comma > -1 && dot > -1) text = comma > dot ? text.replace(/\./g, '').replace(',', '.') : text.replace(/,/g, '');
                    else if (comma > -1) text = text.replace(',', '.');
                } else {
                    const thousands = numberFormat.thousands.trim();
                    if (thousands !== '' && text.includes(thousands)) {
                        if (!grouped.test(text)) return String(raw);
                        text = text.split(thousands).join('');
                    }
                    if (numberFormat.decimal !== '.') text = text.replace(numberFormat.decimal, '.');
                }
                const value = Number(text);
                return text !== '' && Number.isFinite(value) ? value : String(raw);
            },
            plain(value) { return String(value).replace('.', numberFormat.decimal); },
        };
    })();
</script>
