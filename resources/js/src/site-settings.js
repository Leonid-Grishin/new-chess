export function getSitePhone() {
  const {sitePhone, sitePhoneLink} = document.body.dataset;

  return {text: sitePhone, link: `tel:${sitePhoneLink}`};
}
