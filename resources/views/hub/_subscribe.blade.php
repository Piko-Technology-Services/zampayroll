<section class="hub-sub-box" id="subscribe">
    <div>
        <h2>Get new training and events first</h2>
        <p>We'll email you when something new is posted. WhatsApp updates are coming soon.</p>
    </div>
    <form method="POST" action="{{ route('hub.subscribe') }}">
        @csrf
        <div class="hp" aria-hidden="true"><label for="sub_website">Leave this empty</label><input type="text" name="website" id="sub_website" tabindex="-1" autocomplete="off"></div>
        <label for="sub_email" class="visually-hidden" style="position:absolute;width:1px;height:1px;overflow:hidden">Email address</label>
        <input type="email" id="sub_email" name="email" placeholder="you@example.com" required autocomplete="email">
        <button class="btn btn-primary" type="submit">Keep me updated</button>
    </form>
</section>
