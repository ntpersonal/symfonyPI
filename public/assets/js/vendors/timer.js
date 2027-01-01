(function () {
    var countdownEl = document.getElementById("sportifyNextMatchCountdown");
    if (!countdownEl) {
        return;
    }

    var daysEl = document.getElementById("days");
    var hoursEl = document.getElementById("hours");
    var minsEl = document.getElementById("mins");
    var secondsEl = document.getElementById("seconds");
    var kickoffEl = document.getElementById("kickoff-msg");

    if (!daysEl || !hoursEl || !minsEl || !secondsEl) {
        return;
    }

    var target = new Date(countdownEl.getAttribute("data-target")).getTime();
    if (isNaN(target)) {
        return;
    }

    function formatTime(time) {
        return time < 10 ? "0" + time : time;
    }

    function countdown() {
        var diff = Math.max(0, target - Date.now());
        if (diff <= 0) {
            daysEl.textContent = "0";
            hoursEl.textContent = "0";
            minsEl.textContent = "0";
            secondsEl.textContent = "0";
            if (kickoffEl) {
                kickoffEl.textContent = "Kick-off";
            }
            return;
        }
        if (kickoffEl) {
            kickoffEl.textContent = "";
        }
        var d = Math.floor(diff / (1000 * 60 * 60 * 24));
        var h = Math.floor((diff / (1000 * 60 * 60)) % 24);
        var m = Math.floor((diff / (1000 * 60)) % 60);
        var s = Math.floor((diff / 1000) % 60);
        daysEl.textContent = d;
        hoursEl.textContent = formatTime(h);
        minsEl.textContent = formatTime(m);
        secondsEl.textContent = formatTime(s);
    }

    countdown();
    setInterval(countdown, 1000);
})();