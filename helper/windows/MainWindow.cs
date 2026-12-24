using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Reflection;
using System.Threading;
using System.Windows.Forms;

/// <summary>Shows how the helper is and leads through what is missing.</summary>
class MainWindow : Form
{
    const int TextWidth = 420;

    public event Action<object> Asked;
    public event Action OpenAppAsked;
    public event Action PauseAsked;

    readonly Installation installation;
    readonly Startup startup;
    readonly PictureBox picture = new PictureBox { Size = new Size(32, 32), Margin = new Padding(0, 2, 10, 0), SizeMode = PictureBoxSizeMode.StretchImage };
    readonly Label title = new Label { AutoSize = true };
    readonly Label text = Paragraph("");
    readonly FlowLayoutPanel linking = Column();
    readonly TextBox server = new TextBox { Width = TextWidth };
    readonly TextBox code = new TextBox { Width = 160, CharacterCasing = CharacterCasing.Upper, MaxLength = 32 };
    readonly Button link;
    readonly Label linkAnswer = Paragraph("");
    readonly FlowLayoutPanel working = Column();
    readonly FlowLayoutPanel ais = Column();
    readonly FlowLayoutPanel update = Column();
    readonly Label updateText = Paragraph("");
    readonly Button pause;
    readonly Button openApp;
    readonly Button forget;
    readonly CheckBox start = new CheckBox { AutoSize = true, Margin = new Padding(3, 12, 3, 3) };
    readonly Label answer = Paragraph("");
    string shownAis;

    public MainWindow(Installation installation)
    {
        this.installation = installation;
        startup = new Startup(installation.Id, Application.ExecutablePath);

        Text = installation.Name;
        Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);
        Font = new Font("Segoe UI", 9.75f);
        AutoScaleMode = AutoScaleMode.Dpi;
        AutoSize = true;
        AutoSizeMode = AutoSizeMode.GrowAndShrink;
        FormBorderStyle = FormBorderStyle.FixedSingle;
        MaximizeBox = false;
        StartPosition = FormStartPosition.CenterScreen;
        BackColor = SystemColors.Window;
        ForeColor = SystemColors.WindowText;
        Padding = new Padding(16);

        title.Font = new Font(Font.FontFamily, 13f, FontStyle.Bold);
        link = Action("window.link", Link);
        pause = Action("window.pause", delegate { PauseAsked(); });
        openApp = Action("window.open_app", delegate { OpenAppAsked(); });
        forget = Action("window.forget_linkedin", ForgetLinkedIn);
        start.Text = installation.Text("window.start_with_windows");
        // `Click` and not `CheckedChanged`, which also fires from the code.
        start.Click += delegate { startup.IsOn = start.Checked; start.Checked = startup.IsOn; };

        FlowLayoutPanel titles = Column();
        titles.Controls.Add(title);
        titles.Controls.Add(text);
        text.MaximumSize = new Size(TextWidth - 48, 0);

        linking.Controls.Add(Paragraph(installation.Text("window.link_help")));
        linking.Controls.Add(Field("window.server", server));
        linking.Controls.Add(server);
        linking.Controls.Add(Field("window.code", code));
        linking.Controls.Add(code);
        linking.Controls.Add(link);
        linking.Controls.Add(linkAnswer);

        update.Controls.Add(updateText);
        working.Controls.Add(ais);
        working.Controls.Add(update);
        working.Controls.Add(Row(openApp, pause, forget));

        FlowLayoutPanel all = Column();
        all.Controls.Add(Row(picture, titles));
        all.Controls.Add(linking);
        all.Controls.Add(working);
        all.Controls.Add(start);
        all.Controls.Add(Row(Action("window.diagnostics", Diagnostics)));
        all.Controls.Add(answer);
        Controls.Add(all);
        all.Location = new Point(16, 16);
    }

    public void Open()
    {
        start.Checked = startup.IsOn;
        Show();

        if (WindowState == FormWindowState.Minimized)
        {
            WindowState = FormWindowState.Normal;
        }

        Activate();
    }

    public void ShowStatus(Status status)
    {
        Image old = picture.Image;
        picture.Image = StateIcon.DrawBitmap(status.State, 64);

        if (old != null)
        {
            old.Dispose();
        }

        title.Text = installation.Text("window.state_" + status.State);
        text.Text = status.Text;
        linking.Visible = !status.IsLinked;
        working.Visible = status.IsLinked;
        AcceptButton = status.IsLinked ? null : link;
        openApp.Enabled = status.Server != null;
        pause.Text = installation.Text(status.IsPaused ? "window.resume" : "window.pause");
        update.Visible = status.Update != null;
        updateText.Text = status.Update == null ? "" : status.Update + " " + installation.Text("window.update_help");
        ShowAis(status.Ais);
    }

    public void ShowAnswer(string command, bool ok, string message)
    {
        Label place = command == "link" ? linkAnswer : answer;
        place.ForeColor = ok ? SystemColors.WindowText : Color.FromArgb(185, 28, 28);
        place.Text = message;
        link.Enabled = true;
        forget.Enabled = true;

        if (command == "link" && ok)
        {
            code.Clear();
            answer.Text = "";
        }
    }

    /// <summary>Only when they changed, so a button does not vanish under the mouse.</summary>
    void ShowAis(List<Status.Ai> list)
    {
        string now = Json.Write(list);

        if (now == shownAis)
        {
            return;
        }

        shownAis = now;

        while (ais.Controls.Count > 0)
        {
            ais.Controls[0].Dispose();
        }

        bool isMissing = false;

        foreach (Status.Ai item in list)
        {
            Status.Ai ai = item;
            ais.Controls.Add(Paragraph(ai.Text));

            if (ai.Status == "signed_out")
            {
                isMissing = true;
                ais.Controls.Add(Action("window.sign_in", delegate { SignIn(ai.Name); }));
            }
            else if (ai.Status == "missing")
            {
                isMissing = true;
                ais.Controls.Add(Action("window.install", delegate { Links.Open(ai.Install); }));
            }
        }

        if (isMissing)
        {
            ais.Controls.Add(Action("window.check", delegate { Asked(new { command = "check" }); }));
        }
    }

    void Link()
    {
        link.Enabled = false;
        linkAnswer.ForeColor = SystemColors.WindowText;
        linkAnswer.Text = installation.Text("window.linking");
        Asked(new { command = "link", server = server.Text.Trim(), code = code.Text });
    }

    /// <summary>The AI signs in by itself, in a window of its own.</summary>
    void SignIn(string ai)
    {
        ProcessStartInfo helper = installation.Helper("sign-in " + ai);
        Process process = new Process { StartInfo = helper, EnableRaisingEvents = true };
        process.Exited += delegate
        {
            BeginInvoke(new Action(delegate { Asked(new { command = "check" }); }));
            process.Dispose();
        };
        process.Start();
    }

    void ForgetLinkedIn()
    {
        DialogResult choice = MessageBox.Show(
            this,
            installation.Text("window.forget_linkedin_confirm"),
            installation.Text("window.forget_linkedin"),
            MessageBoxButtons.OKCancel,
            MessageBoxIcon.Question,
            MessageBoxDefaultButton.Button2);

        if (choice == DialogResult.OK)
        {
            forget.Enabled = false;
            Asked(new { command = "forget-linkedin" });
        }
    }

    void Diagnostics()
    {
        using (SaveFileDialog dialog = new SaveFileDialog())
        {
            dialog.FileName = installation.Id + "-" + DateTime.Now.ToString("yyyy-MM-dd") + ".json";
            dialog.Filter = "JSON|*.json";

            if (dialog.ShowDialog(this) == DialogResult.OK)
            {
                Asked(new { command = "diagnostics", file = dialog.FileName });
            }
        }
    }

    Button Action(string key, Action action)
    {
        Button button = new Button
        {
            Text = installation.Text(key),
            AutoSize = true,
            AutoSizeMode = AutoSizeMode.GrowAndShrink,
            Padding = new Padding(6, 3, 6, 3),
            Margin = new Padding(3, 4, 6, 4),
            UseVisualStyleBackColor = true,
        };
        button.Click += delegate { action(); };

        return button;
    }

    Label Field(string key, Control field)
    {
        field.AccessibleName = installation.Text(key);

        return new Label { Text = installation.Text(key), AutoSize = true, Margin = new Padding(3, 8, 3, 2) };
    }

    static Label Paragraph(string text)
    {
        return new Label { Text = text, AutoSize = true, MaximumSize = new Size(TextWidth, 0), Margin = new Padding(3, 4, 3, 4), UseMnemonic = false };
    }

    static FlowLayoutPanel Column()
    {
        return Panel(FlowDirection.TopDown);
    }

    static FlowLayoutPanel Row(params Control[] controls)
    {
        FlowLayoutPanel row = Panel(FlowDirection.LeftToRight);
        row.Controls.AddRange(controls);

        return row;
    }

    static FlowLayoutPanel Panel(FlowDirection direction)
    {
        return new FlowLayoutPanel
        {
            FlowDirection = direction,
            WrapContents = false,
            AutoSize = true,
            AutoSizeMode = AutoSizeMode.GrowAndShrink,
            Margin = new Padding(0, 4, 0, 4),
        };
    }
}
