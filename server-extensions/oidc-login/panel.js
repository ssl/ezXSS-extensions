(function (EZ) {
  "use strict";

  if (!EZ.auth || !EZ.auth.showLogin) { return; }

  var showLogin = EZ.auth.showLogin;
  var pendingError = null;

  var match = /[#&]sso-error=([^&]*)/.exec(location.hash);
  if (match) {
    pendingError = decodeURIComponent(match[1]);
    history.replaceState(null, "", location.pathname + location.search);
  }

  function mount() {
    var form = document.getElementById("login-form");
    if (!form || form.querySelector("[data-sso]")) { return; }

    EZ.api.get("/sso", { noGlobalError: true }).then(function (res) {
      var data = res.data || {};
      var providers = data.providers || [];
      if (!providers.length || form.querySelector("[data-sso]")) { return; }

      if (data.only) {
        Array.prototype.forEach.call(form.children, function (child) {
          if (child.id !== "login-error") { child.hidden = true; }
        });
        var signup = document.getElementById("auth-signup");
        if (signup) { signup.remove(); }
      }

      providers.forEach(function (provider, i) {
        var button = document.createElement("a");
        button.setAttribute("data-sso", provider.id);
        button.className = (data.only && i === 0) ? "btn btn--primary btn--block" : "btn btn--block";
        button.href = "/sso/" + encodeURIComponent(provider.id);
        button.textContent = "Sign in with " + provider.label;
        if (!data.only || i > 0) { button.style.marginTop = "8px"; }
        form.appendChild(button);
      });
    })["catch"](function () {});
  }

  EZ.auth.showLogin = function () {
    showLogin.apply(this, arguments);
    mount();
    if (pendingError) {
      var box = document.getElementById("login-error");
      if (box) { box.textContent = pendingError; box.hidden = false; }
      pendingError = null;
    }
  };
})(window.EZ);
